<?php
/**
 * Tests that the codes the notification module reports never collide with an error-table code or another module's
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Notification;

use PHPUnit\Framework\TestCase;
use SEOCart\Catalog\Domain\ReportCode as CatalogReportCode;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Platform\Database\ReportCode as DatabaseReportCode;
use SEOCart\Platform\Events\ReportCode as EventsReportCode;
use SEOCart\Platform\Http\ReportCode as HttpReportCode;
use SEOCart\Platform\Jobs\JobHandlers;
use SEOCart\Platform\Jobs\ReportCode as JobsReportCode;
use SEOCart\Platform\Logging\Level;
use SEOCart\Platform\Logging\ReportCode as LoggingReportCode;
use SEOCart\Support\Error\ErrorCode;
use SEOCart\Support\Error\ErrorTable;
use SEOCart\Tests\Support\ErrorCatalogs;
use SEOCart\Tests\Unit\Support\PhpSource;

/**
 * Keeps the notification module's reporter vocabulary in one list, apart from the error table and from every other reporter.
 *
 * A code in ReportCode reaches the log and doctor, never a client. Every `notification.` name the
 * module's source spells is a case of the enum, the row of its one error, or the name of one of
 * its jobs.
 *
 * Planted violation: in SendMessage::skip(), report the string `'notification.skipped_planted'`
 * instead of the enum's case: the last test fails.
 *
 * @since 0.2.0
 *
 * @group contract
 */
final class ReportCodeTest extends TestCase {

	/**
	 * Tests that no reported code is an error-table code or another module's reported code.
	 *
	 * @since 0.2.0
	 */
	public function test_no_reported_code_is_taken_elsewhere(): void {
		$taken = self::errorTableCodes();

		foreach ( array( CatalogReportCode::class, DatabaseReportCode::class, EventsReportCode::class, HttpReportCode::class, JobsReportCode::class, LoggingReportCode::class ) as $enum ) {
			foreach ( $enum::cases() as $code ) {
				$taken[] = $code->value;
			}
		}

		$this->assertSame( array(), array_values( array_intersect( self::reported(), $taken ) ), 'A code the notification module reports is a code of the error table or of another module.' );
	}

	/**
	 * Tests the module's seven codes: their names, their levels and their sentences, and that the enum is no error catalog.
	 *
	 * @since 0.2.0
	 */
	public function test_the_seven_codes_and_their_levels(): void {
		$levels = array();

		foreach ( ReportCode::cases() as $code ) {
			$this->assertMatchesRegularExpression( '/^notification\.[a-z][a-z0-9_]*$/', $code->value );
			$this->assertStringEndsWith( '.', $code->message() );
			$this->assertDoesNotMatchRegularExpression( '/%|\{/', $code->message(), 'A line\'s sentence is fixed; its values are in its context.' );

			$levels[ $code->value ] = $code->level();
		}

		$this->assertSame(
			array(
				'notification.decision_failed' => Level::Error,
				'notification.queue_failed'    => Level::Warning,
				'notification.send_refused'    => Level::Warning,
				'notification.gave_up'         => Level::Error,
				'notification.skipped'         => Level::Info,
				'notification.expired'         => Level::Info,
				'notification.recovered'       => Level::Warning,
			),
			$levels
		);
		$this->assertNotContains( ErrorCode::class, ( new \ReflectionEnum( ReportCode::class ) )->getInterfaceNames(), 'Reported codes are never raised, so they are not a catalog.' );
	}

	/**
	 * Tests that the module spells no `notification.` name that is neither a reported code, its error, nor one of its jobs.
	 *
	 * @since 0.2.0
	 */
	public function test_every_notification_name_in_the_module_is_declared(): void {
		$declared = array_merge( self::errorTableCodes(), self::reported(), self::jobNames() );
		$spelled  = array();

		foreach ( PhpSource::files( 'src/Notification' ) as $source ) {
			preg_match_all( '/[\'"](notification\.[a-z0-9_]+)[\'"]/', $source, $matches );

			$spelled = array_merge( $spelled, $matches[1] );
		}

		$this->assertNotSame( array(), $spelled, 'The module spells its codes, so the search must find them.' );
		$this->assertSame( array(), array_values( array_diff( array_unique( $spelled ), $declared ) ), 'A notification name is spelled outside ReportCode, the error table and the jobs.' );
	}

	/**
	 * Returns the module's reported codes.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The codes.
	 */
	private static function reported(): array {
		return array_map( static fn( ReportCode $code ): string => $code->value, ReportCode::cases() );
	}

	/**
	 * Returns the names of the module's jobs, as the job registry lists them.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The names.
	 */
	private static function jobNames(): array {
		$names = array();

		foreach ( JobHandlers::PRODUCTION as $class ) {
			if ( str_starts_with( $class::name(), 'notification.' ) ) {
				$names[] = $class::name();
			}
		}

		return $names;
	}

	/**
	 * Returns every code of the error table composed from the catalogs under src/.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The codes.
	 */
	private static function errorTableCodes(): array {
		$codes = array();

		foreach ( ErrorTable::compose( ...array_keys( ErrorCatalogs::under( 'src' ) ) )->definitions() as $row ) {
			$codes[] = (string) $row->code()->value;
		}

		return $codes;
	}
}
