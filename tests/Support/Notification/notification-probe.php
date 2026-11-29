<?php
/**
 * Queues a message, runs one attempt of its send or the plugin's due jobs, or turns Safe Mode on, in a process of its own, through the kernel's wiring, and reports how it ended
 *
 * Usage: php tests/Support/Notification/notification-probe.php <result-file> queue <request>
 *        php tests/Support/Notification/notification-probe.php <result-file> send <request>
 *        php tests/Support/Notification/notification-probe.php <result-file> run <request>
 *        php tests/Support/Notification/notification-probe.php <result-file> safe-mode <request>
 *
 * The notification concurrency and crash tests start this script through
 * ChildProcessProbe::start(), so that a message is queued or sent on a connection of its own while
 * the test's own connection holds a lock or a claim, or so that a send can die the way a process
 * does. It boots WordPress against the installed test site with the plugin loaded, so Action
 * Scheduler is ready and WordPress's mock mailer stands in for the transport, and builds the
 * container with KernelContainer over a Database whose guards throw, as the tests' do; the
 * transaction manager is the connection itself.
 *
 * - `queue`: the request is base64 of a JSON object: `message_key`, a key of the catalogue;
 *   `order_id`; `source_key`; and `occurred_at`, the deciding fact's instant, UTC, as
 *   `Y-m-d H:i:s.u`. The message is queued through Notifications::queue(). The report names the
 *   row's id the queue answered (`id`).
 * - `send`: the request's `id` is a row's, whose send job runs one attempt through
 *   SendMessage::handle(). Its `die`, when given, kills the process with SIGKILL, as a process
 *   that dies does: `after_claim` once the claim has committed, as the send is about to read the
 *   row it claimed; `after_send` once the transport accepted the mail and before the attempt is
 *   closed, after the mail's headers were written to the request's `capture` file. The report
 *   names what handle() returned (`returned`) and the headers of every mail the mock recorded
 *   (`mails`).
 * - `run`: the plugin's due jobs run through JobRunner::runDue(), as `wp seocart jobs run` runs
 *   them, so a send runs as a job of Action Scheduler's, under the runner's claim. The request's
 *   `die` and `capture` act as for `send`, and a runner killed so leaves its job running. The
 *   report names how many jobs ran (`ran`) and the headers of every mail the mock recorded.
 * - `safe-mode`: Safe Mode is turned on by hand, through SafeMode::enter(), as `wp seocart
 *   safe-mode on` does; the request is unused. The report says whether it is on (`on`).
 *
 * Any other failure is reported as `failure`.
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\TransactionManager;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Platform\Kernel\SafeMode;
use SEOCart\Platform\Kernel\SafeModeStatus;
use SEOCart\Tests\Support\KernelContainer;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The probe writes its report, and a mail's headers, to the files its parent reads.

if ( 'cli' !== PHP_SAPI || ! isset( $argv[1], $argv[2], $argv[3] ) || ! in_array( $argv[2], array( 'queue', 'send', 'run', 'safe-mode' ), true ) ) {
	fwrite( STDERR, 'Usage: php tests/Support/Notification/notification-probe.php <result-file> <queue|send|run|safe-mode> <request>' . PHP_EOL );

	exit( 2 );
}

/*
 * The WordPress test bootstrap deletes every post when it loads, and the products of the calling
 * test's orders are its own. Deletions are refused until WordPress has loaded. Hooks added before
 * WordPress loads are kept in this array shape until plugin.php builds them.
 */
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress is not loaded yet; this is how a hook is added before it is.
$GLOBALS['wp_filter']['pre_delete_post'][ PHP_INT_MIN ][] = array(
	'function'      => static fn(): bool => false,
	'accepted_args' => 1,
);

require dirname( __DIR__, 2 ) . '/bootstrap-integration.php';

remove_all_filters( 'pre_delete_post', PHP_INT_MIN );

global $wpdb;

$seocart_probe_request = (array) json_decode( (string) base64_decode( $argv[3], true ), true );
$seocart_probe_db      = new Database( $wpdb, true, static function (): void {} );
$seocart_probe_kernel  = KernelContainer::build(
	$seocart_probe_db,
	static function (): void {},
	array( TransactionManager::class => static fn(): TransactionManager => $seocart_probe_db )
);
$seocart_probe_die     = (string) ( $seocart_probe_request['die'] ?? '' );

if ( 'after_claim' === $seocart_probe_die ) {
	add_filter(
		'query',
		static function ( string $query ): string {
			if ( str_starts_with( $query, 'SELECT id, uuid, message_key' ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- No posix extension on every host: the shell kills the process.
				exec( 'kill -9 ' . getmypid() );
			}

			return $query;
		}
	);
}

if ( 'after_send' === $seocart_probe_die ) {
	add_action(
		'wp_mail_succeeded',
		static function () use ( $seocart_probe_request ): void {
			file_put_contents( (string) $seocart_probe_request['capture'], (string) tests_retrieve_phpmailer_instance()->get_sent( 0 )->header );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- No posix extension on every host: the shell kills the process.
			exec( 'kill -9 ' . getmypid() );
		}
	);
}

try {
	if ( 'queue' === $argv[2] ) {
		$seocart_probe_definition = MessageCatalogue::find( MessageCatalogue::all(), (string) ( $seocart_probe_request['message_key'] ?? '' ) );

		if ( null === $seocart_probe_definition ) {
			throw new RuntimeException( 'The catalogue has no such message.' );
		}

		$seocart_probe_outcome = array(
			'id' => $seocart_probe_kernel->get( Notifications::class )->queue(
				$seocart_probe_definition,
				new MessageSubject( (int) ( $seocart_probe_request['order_id'] ?? 0 ) ),
				(string) ( $seocart_probe_request['source_key'] ?? '' ),
				new DateTimeImmutable( (string) ( $seocart_probe_request['occurred_at'] ?? '' ), new DateTimeZone( 'UTC' ) ),
				null
			),
		);
	} elseif ( 'run' === $argv[2] ) {
		reset_phpmailer_instance();
		remove_all_actions( JobRunner::HOOK );

		$seocart_probe_outcome = array(
			'ran'   => $seocart_probe_kernel->get( JobRunner::class )->runDue( 30, 'probe' )['ran'],
			'mails' => array_map( static fn( $mail ): string => (string) $mail['header'], tests_retrieve_phpmailer_instance()->mock_sent ),
		);
	} elseif ( 'safe-mode' === $argv[2] ) {
		$seocart_probe_kernel->get( SafeMode::class )->enter( SafeModeStatus::Manual );

		$seocart_probe_outcome = array( 'on' => $seocart_probe_kernel->get( SafeMode::class )->isActive() );
	} else {
		reset_phpmailer_instance();

		$seocart_probe_outcome = array(
			'returned' => $seocart_probe_kernel->get( SendMessage::class )->handle( array( 'id' => (int) ( $seocart_probe_request['id'] ?? 0 ) ) ),
			'mails'    => array_map( static fn( $mail ): string => (string) $mail['header'], tests_retrieve_phpmailer_instance()->mock_sent ),
		);
	}
} catch ( Throwable $seocart_probe_failure ) {
	$seocart_probe_outcome = array( 'failure' => get_class( $seocart_probe_failure ) . ': ' . $seocart_probe_failure->getMessage() );
}

file_put_contents( $argv[1], (string) wp_json_encode( $seocart_probe_outcome ) );
