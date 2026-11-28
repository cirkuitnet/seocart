<?php
/**
 * MysqlPaymentRepository: every statement of the payment tables, over the plugin's Database
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Payment\Infrastructure;

use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Order\Application\UnreconciledMoney;
use SEOCart\Payment\Domain\IntentRef;
use SEOCart\Payment\Domain\IntentStatus;
use SEOCart\Payment\Domain\IntentTransitions;
use SEOCart\Payment\Domain\OfflinePaymentEvidence;
use SEOCart\Payment\Domain\PaymentIntent;
use SEOCart\Payment\Domain\PaymentRepository;
use SEOCart\Payment\Domain\VoidReason;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\Exception\DuplicateKey;
use SEOCart\Platform\Database\ModuleStatements;
use SEOCart\Support\Currency;
use SEOCart\Support\IdGenerator;
use SEOCart\Support\Money;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a caller's programming error to the developer; they are never HTML.

/**
 * The payment repository on MySQL: the one class that sends SQL to the payment tables.
 *
 * Owns one fact: the text of every payment statement, as public constants, so a concurrency test
 * sends exactly the statement this class sends, and a test can read from the constants alone that
 * no statement changes a ledger row or names another module's table.
 *
 * An intent's state changes only through the APPLY_ statements and the two that make it wait,
 * each a conditional update whose `{list}` is IntentTransitions::allowedFrom() for its target, so
 * the database refuses a transition the table does not allow. An approval's statement also
 * requires the intent's currency to be the result's and its base currency to be the order's, and
 * a capture or a refund carries its amount cap, in the same WHERE clause: the database checks
 * again what the service checked before it. `updated_at`
 * always moves forward, so one affected row means the WHERE clause matched. The ledger insert is
 * the claim that applies a result once: its unique key is the provider, the provider object and
 * the operation, and a duplicate is reported, never raised.
 *
 * The reads for `doctor` live here too, because they are payment SQL; they are not part of the
 * port the service sees. So does the order service's one read of the ledger, when an order's
 * newest money a person must reconcile was recorded (UnreconciledMoney): the order module names
 * no payment table.
 *
 * @since 0.1.0
 */
final class MysqlPaymentRepository implements PaymentRepository, UnreconciledMoney {

	/**
	 * An intent, in its first state.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INSERT_INTENT = "INSERT INTO {payment_intents} SET uuid = %s, order_id = %d, gateway_id = %s, mode = %s, status = 'created', amount_minor = %d, currency = %s, "
		. 'conversion_context_id = %d, base_currency = %s, base_amount_minor = %d, created_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)';

	/**
	 * The intent's lock: a locking read of what applying a result decides from, and the first lock of the transaction that applies it.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const LOCK_INTENT = 'SELECT id, uuid, order_id, gateway_id, mode, status, amount_minor, currency, base_amount_minor, base_currency, conversion_context_id, '
		. 'authorized_minor, captured_minor, refunded_minor, provider_intent_id, created_at FROM {payment_intents} WHERE uuid = %s FOR UPDATE';

	/**
	 * The intent, read without a lock before a gateway call.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_INTENT = 'SELECT id, uuid, order_id, gateway_id, mode, status, amount_minor, currency, base_amount_minor, base_currency, conversion_context_id, '
		. 'authorized_minor, captured_minor, refunded_minor, provider_intent_id, created_at FROM {payment_intents} WHERE uuid = %s';

	/**
	 * When the newest ledger row of an intent that the projection refused was recorded, on the `intent_created` key; NULL when it has none.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NEWEST_UNAPPLIED_OF_INTENT = 'SELECT MAX( created_at ) AS newest FROM {payment_transactions} WHERE intent_id = %d AND applied = 0';

	/**
	 * When the newest ledger row of an order that the projection refused was recorded, on the `order_created` key: what a clearance of the order's unreconciled money is dated after.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NEWEST_UNAPPLIED = 'SELECT MAX( created_at ) AS newest FROM {payment_transactions} WHERE order_id = %d AND applied = 0';

	/**
	 * A ledger row: the claim that applies a result once. 0 and '' stand for no settlement, no object, no error, no actor and no correlation id.
	 *
	 * The row is dated by the database clock, and after the time its last value names, by a
	 * microsecond at least: for a row parked for a person, the order's last clearance, so a clock
	 * that stepped back since the clearance cannot date the row before it, where the clearance
	 * would free the payment's refunds of it with the order flagged. Any other row is given
	 * MysqlRefundRepository::NEVER_RECONCILED, and is dated by the clock alone.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Dated after a time it is given.
	 *
	 * @var string
	 */
	public const INSERT_TRANSACTION = 'INSERT INTO {payment_transactions} SET uuid = %s, intent_id = %d, order_id = %d, operation = %s, amount_minor = %d, currency = %s, '
		. 'conversion_context_id = %d, base_currency = %s, base_amount_minor = %d, '
		. "settlement_currency = NULLIF( %s, '' ), settlement_amount_minor = IF( %d = 1, %d, NULL ), settlement_rate = NULLIF( %s, '' ), "
		. "settlement_fee_minor = IF( %d = 1, %d, NULL ), settlement_source = NULLIF( %s, '' ), "
		. "provider = %s, provider_object_id = NULLIF( %s, '' ), result = %s, applied = %d, error_code = NULLIF( %s, '' ), "
		. "actor_type = %s, actor_id = NULLIF( %d, 0 ), correlation_id = NULLIF( %s, '' ), created_at = GREATEST( UTC_TIMESTAMP(6), CAST( %s AS DATETIME(6) ) + INTERVAL 1 MICROSECOND )";

	/**
	 * The row a result was first recorded in, by the key that claims it: its provider object's outcome of the operation.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 By the outcome too: another outcome of the same object is another result.
	 *
	 * @var string
	 */
	public const FIND_TRANSACTION = 'SELECT id FROM {payment_transactions} WHERE provider = %s AND provider_object_id = %s AND operation = %s AND result = %s';

	/**
	 * An authorization: the intent authorized for the amount, with the provider's reference recorded if none was.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPLY_AUTHORIZE = "UPDATE {payment_intents} SET status = 'authorized', authorized_minor = authorized_minor + %d, base_authorized_minor = base_authorized_minor + %d, "
		. "provider_intent_id = COALESCE( provider_intent_id, NULLIF( %s, '' ) ), updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) "
		. 'WHERE id = %d AND currency = %s AND base_currency = %s AND status IN ({list})';

	/**
	 * A capture: never more than was authorized, or, for an intent the gateway captured while processing, than the intent's amount.
	 *
	 * An intent the gateway authorized and captured at once goes from processing to captured with
	 * nothing authorized before, so its cap is its frozen amount; the WHERE clause reads the state
	 * the row is in before the update.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPLY_CAPTURE = "UPDATE {payment_intents} SET status = 'captured', captured_minor = captured_minor + %d, base_captured_minor = base_captured_minor + %d, "
		. 'updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) '
		. "WHERE id = %d AND currency = %s AND base_currency = %s AND status IN ({list}) AND captured_minor + %d <= IF( status = 'processing', amount_minor, authorized_minor )";

	/**
	 * A refund: of more than nothing, and never more than was captured, in either currency; the intent is refunded once everything captured is.
	 *
	 * The status is assigned first, so it reads refunded_minor before the refund is added: MySQL
	 * evaluates a single-table UPDATE's assignments from left to right.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPLY_REFUND = "UPDATE {payment_intents} SET status = IF( refunded_minor + %d >= captured_minor, 'refunded', 'partially_refunded' ), "
		. 'refunded_minor = refunded_minor + %d, base_refunded_minor = base_refunded_minor + %d, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) '
		. 'WHERE id = %d AND currency = %s AND base_currency = %s AND status IN ({list}) AND %d > 0 AND captured_minor - refunded_minor >= %d AND base_captured_minor - base_refunded_minor >= %d';

	/**
	 * A void: the intent's authorization cancelled, with why; no amount moves, and what was authorized stays recorded as authorized.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const APPLY_VOID = "UPDATE {payment_intents} SET status = 'voided', voided_reason = %s, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) "
		. 'WHERE id = %d AND currency = %s AND base_currency = %s AND status IN ({list})';

	/**
	 * A decline: the intent failed.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPLY_DECLINE = "UPDATE {payment_intents} SET status = 'failed', updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) WHERE id = %d AND status IN ({list})";

	/**
	 * The customer must act: the intent waits for them until a time set by the database clock.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REQUIRE_ACTION = "UPDATE {payment_intents} SET status = 'requires_action', provider_intent_id = COALESCE( provider_intent_id, NULLIF( %s, '' ) ), "
		. 'customer_action_expires_at = UTC_TIMESTAMP() + INTERVAL %d SECOND, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) '
		. 'WHERE id = %d AND status IN ({list})';

	/**
	 * The gateway is still deciding: the intent waits for it until a time set by the database clock.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MARK_PROCESSING = "UPDATE {payment_intents} SET status = 'processing', provider_intent_id = COALESCE( provider_intent_id, NULLIF( %s, '' ) ), "
		. 'customer_action_expires_at = UTC_TIMESTAMP() + INTERVAL %d SECOND, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) '
		. 'WHERE id = %d AND status IN ({list})';

	/**
	 * A page of the intents in some states that have not changed for a while by the database clock, in the order they were created, after the uuid of the page before, each with its gateway, mode and age, and when its wait runs out and whether it has.
	 *
	 * Uuids are time-ordered, so the uuid order is the order of creation, and a caller that pages
	 * from the last uuid it read reaches every waiting intent, however many the gateway never answers.
	 * Whether a wait has run out, and how old an intent is, are judged by the database clock, the
	 * one that set them.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const STALE_INTENTS = 'SELECT uuid, order_id, gateway_id, mode, status, provider_intent_id, amount_minor, currency, customer_action_expires_at, customer_action_expires_at <= UTC_TIMESTAMP() AS expired, TIMESTAMPDIFF( SECOND, created_at, UTC_TIMESTAMP(6) ) AS age_seconds FROM {payment_intents} WHERE status IN ({list}) AND updated_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND AND uuid > %s ORDER BY uuid LIMIT %d';

	/**
	 * One intent by its public identifier, as reconciliation sees an intent: its gateway, mode and age, and when its wait runs out and whether it has.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FIND_INTENT_REF = 'SELECT uuid, order_id, gateway_id, mode, status, provider_intent_id, amount_minor, currency, customer_action_expires_at, customer_action_expires_at <= UTC_TIMESTAMP() AS expired, TIMESTAMPDIFF( SECOND, created_at, UTC_TIMESTAMP(6) ) AS age_seconds FROM {payment_intents} WHERE uuid = %s';

	/**
	 * One intent by its gateway's own reference to it, on the `gateway_provider_intent` key, read as FIND_INTENT_REF reads one by its uuid.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FIND_INTENT_BY_PROVIDER = 'SELECT uuid, order_id, gateway_id, mode, status, provider_intent_id, amount_minor, currency, customer_action_expires_at, customer_action_expires_at <= UTC_TIMESTAMP() AS expired, TIMESTAMPDIFF( SECOND, created_at, UTC_TIMESTAMP(6) ) AS age_seconds FROM {payment_intents} WHERE gateway_id = %s AND provider_intent_id = %s';

	/**
	 * The open intents, counted per gateway and mode: how many, how many still wait for their authorization's answer, and how long the longest-waiting has gone unchanged, by the database clock.
	 *
	 * The states filter reads the status index; the grouping is over the open intents only.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const OPEN_INTENTS = "SELECT gateway_id, mode, COUNT(*) AS open, SUM( status <> 'authorized' ) AS waiting, "
		. "MAX( IF( status <> 'authorized', TIMESTAMPDIFF( SECOND, updated_at, UTC_TIMESTAMP(6) ), NULL ) ) AS waited_seconds "
		. 'FROM {payment_intents} WHERE status IN ({list}) GROUP BY gateway_id, mode ORDER BY gateway_id, mode';

	/**
	 * A gateway's authorized intents created more than some days ago, by the database clock, counted: on the status index.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZED_OLDER_THAN = "SELECT COUNT(*) AS waiting FROM {payment_intents} WHERE status = 'authorized' AND gateway_id = %s AND created_at < UTC_TIMESTAMP(6) - INTERVAL %d DAY";

	/**
	 * The gateway of an order's first intent: on the `order_id` key, whose entries are in id order within an order.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const GATEWAY_OF = 'SELECT gateway_id FROM {payment_intents} WHERE order_id = %d ORDER BY id LIMIT 1';

	/**
	 * What a person stated of a payment received offline, beside the ledger row of its capture, whose intent, order and actor it takes: one row per ledger row. '' stands for no reference and no note.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INSERT_OFFLINE_PAYMENT = 'INSERT INTO {offline_payments} ( transaction_id, intent_id, order_id, received_on, reference, note, actor_type, actor_id, created_at ) '
		. "SELECT ledger.id, ledger.intent_id, ledger.order_id, %s, NULLIF( %s, '' ), NULLIF( %s, '' ), ledger.actor_type, ledger.actor_id, UTC_TIMESTAMP(6) FROM {payment_transactions} ledger WHERE ledger.id = %d";

	/**
	 * A page of intents by the primary key, after the last id of the page before, each with what its applied, approved ledger rows add up to by operation, in both currencies.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INTENT_LEDGER = 'SELECT i.id, i.uuid, i.authorized_minor, i.captured_minor, i.refunded_minor, i.base_authorized_minor, i.base_captured_minor, i.base_refunded_minor, '
		. "COALESCE( SUM( IF( t.operation = 'authorize', t.amount_minor, 0 ) ), 0 ) AS authorized_sum, COALESCE( SUM( IF( t.operation = 'capture', t.amount_minor, 0 ) ), 0 ) AS captured_sum, "
		. "COALESCE( SUM( IF( t.operation = 'refund', t.amount_minor, 0 ) ), 0 ) AS refunded_sum, COALESCE( SUM( IF( t.operation = 'authorize', t.base_amount_minor, 0 ) ), 0 ) AS base_authorized_sum, "
		. "COALESCE( SUM( IF( t.operation = 'capture', t.base_amount_minor, 0 ) ), 0 ) AS base_captured_sum, COALESCE( SUM( IF( t.operation = 'refund', t.base_amount_minor, 0 ) ), 0 ) AS base_refunded_sum "
		. "FROM {payment_intents} i LEFT JOIN {payment_transactions} t ON t.intent_id = i.id AND t.result = 'approved' AND t.applied = 1 WHERE i.id > %d GROUP BY i.id ORDER BY i.id LIMIT %d";

	/**
	 * Ledger rows of some orders the projection refused, with their intents, on the `order_created` key: money a person must reconcile.
	 *
	 * The ledger keeps such a row for good; the orders are those still flagged for a person, so a
	 * row whose order a person cleared is no longer listed.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Of some orders only.
	 *
	 * @var string
	 */
	public const UNAPPLIED_RESULTS = 'SELECT t.uuid, t.operation, i.uuid AS intent_uuid FROM {payment_transactions} t JOIN {payment_intents} i ON i.id = t.intent_id WHERE t.order_id IN ({list}) AND t.applied = 0 ORDER BY t.id LIMIT %d';

	/**
	 * Refund claims still claimed longer after they were made than any call to the gateway takes, oldest first, with their intents, on the `state_created` key.
	 *
	 * Their age is measured by the database clock, which made them.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const UNSETTLED_REFUND_CLAIMS = 'SELECT c.uuid, i.uuid AS intent_uuid, c.amount_minor, c.currency, TIMESTAMPDIFF( SECOND, c.created_at, UTC_TIMESTAMP() ) AS age_seconds '
		. "FROM {refund_claims} c JOIN {payment_intents} i ON i.id = c.intent_id WHERE c.state = 'claimed' AND c.created_at <= UTC_TIMESTAMP(6) - INTERVAL %d SECOND "
		. 'ORDER BY c.created_at, c.id LIMIT %d';

	/**
	 * Refund claims left for a person that name no ledger row, oldest first, with their intents, on the `state_created` key: the gateway answered each with another refund's result.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const UNRECORDED_REFUND_CLAIMS = 'SELECT c.uuid, i.uuid AS intent_uuid, c.amount_minor, c.currency '
		. "FROM {refund_claims} c JOIN {payment_intents} i ON i.id = c.intent_id WHERE c.state = 'unreconciled' AND c.transaction_id IS NULL "
		. 'ORDER BY c.created_at, c.id LIMIT %d';

	/**
	 * What some orders' intents add up to, in both currencies.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ORDER_SUMS = 'SELECT order_id, SUM( authorized_minor ) AS authorized_sum, SUM( captured_minor ) AS captured_sum, SUM( refunded_minor ) AS refunded_sum, '
		. 'SUM( base_authorized_minor ) AS base_authorized_sum, SUM( base_captured_minor ) AS base_captured_sum, SUM( base_refunded_minor ) AS base_refunded_sum '
		. 'FROM {payment_intents} WHERE order_id IN ({list}) GROUP BY order_id';

	/**
	 * A page of refunds by the primary key, after the last id of the page before: the tax each states beside what its components returned, and the net it states its lines returned beside what they did, in both currencies.
	 *
	 * A refund's lines returned its total less its shipping, fees and tax, before tax; the database
	 * works that out from the header. Each sum is one read of the refund's own rows, on the
	 * `refund_line` and `refund_component` keys, which begin with the refund.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REFUND_SUMS = 'SELECT r.id, r.uuid, r.tax_minor AS tax, r.base_tax_minor AS base_tax, '
		. 'r.total_minor - r.shipping_minor - r.fee_minor - r.tax_minor AS lines_net, r.base_total_minor - r.base_shipping_minor - r.base_fee_minor - r.base_tax_minor AS base_lines_net, '
		. '( SELECT COALESCE( SUM( refund_component.tax_minor ), 0 ) FROM {refund_components} refund_component WHERE refund_component.refund_id = r.id ) AS tax_sum, '
		. '( SELECT COALESCE( SUM( refund_component.base_tax_minor ), 0 ) FROM {refund_components} refund_component WHERE refund_component.refund_id = r.id ) AS base_tax_sum, '
		. '( SELECT COALESCE( SUM( refund_line.net_minor ), 0 ) FROM {refund_lines} refund_line WHERE refund_line.refund_id = r.id ) AS lines_net_sum, '
		. '( SELECT COALESCE( SUM( refund_line.base_net_minor ), 0 ) FROM {refund_lines} refund_line WHERE refund_line.refund_id = r.id ) AS base_lines_net_sum '
		. 'FROM {refunds} r WHERE r.id > %d ORDER BY r.id LIMIT %d';

	/**
	 * The units the refunds returned of some order lines, on the `order_line_id` key.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REFUNDED_UNITS = 'SELECT order_line_id, SUM( quantity ) AS quantity FROM {refund_lines} WHERE order_line_id IN ({list}) GROUP BY order_line_id';

	/**
	 * The module's name, in the messages of a statement that names another module's table.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const MODULE = 'payment';

	/**
	 * Sends the statements, over the payment tables only.
	 *
	 * @since 0.1.0
	 *
	 * @var ModuleStatements
	 */
	private ModuleStatements $statements;

	/**
	 * Mints the uuids of the ledger rows.
	 *
	 * @since 0.1.0
	 *
	 * @var IdGenerator
	 */
	private IdGenerator $ids;

	/**
	 * Creates the repository. Sends nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Database    $db  The connection.
	 * @param IdGenerator $ids Mints the uuids of the ledger rows.
	 */
	public function __construct( Database $db, IdGenerator $ids ) {
		$this->statements = new ModuleStatements( $db, self::MODULE, PaymentTables::moduleNames() );
		$this->ids        = $ids;
	}

	/**
	 * Turns a statement's tokens into wpdb placeholders and its values into arguments, in order, over the payment module's tables.
	 *
	 * The plugin's one token expansion (ModuleStatements::expand()); a concurrency test prepares
	 * the statement connection B sends with it, from the same constant.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException When a token names no payment table, or the values do not match the placeholders.
	 *
	 * @param string   $statement One of this class's constants.
	 * @param array    $values    The values, in placeholder order.
	 * @param callable $tableName Returns a table's full name from its unprefixed name (string).
	 * @return array{0: string, 1: list<mixed>} The statement with wpdb placeholders, and its arguments.
	 *
	 * @phpstan-param list<mixed>              $values
	 * @phpstan-param callable(string): string $tableName
	 */
	public static function expand( string $statement, array $values, callable $tableName ): array {
		return ModuleStatements::expand( $statement, $values, PaymentTables::moduleNames(), $tableName, self::MODULE );
	}

	/**
	 * Inserts an intent in its first state, with its amounts frozen.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $orderId             The order it pays for.
	 * @param string $uuid                Its public identifier.
	 * @param string $gatewayId           The gateway it is paid through.
	 * @param Mode   $mode                The provider mode it is created in.
	 * @param Money  $amount              Its amount, in the order's currency.
	 * @param Money  $baseAmount          Its amount in the base currency, at the order's rate.
	 * @param int    $conversionContextId The rate it is frozen at.
	 * @return int The intent's id.
	 */
	public function insertIntent( int $orderId, string $uuid, string $gatewayId, Mode $mode, Money $amount, Money $baseAmount, int $conversionContextId ): int {
		$this->statements->requireTransaction( __METHOD__ );
		$this->statements->execute( self::INSERT_INTENT, $uuid, $orderId, $gatewayId, $mode->value, $amount->minorUnits(), $amount->currency()->code(), $conversionContextId, $baseAmount->currency()->code(), $baseAmount->minorUnits() );

		return $this->statements->lastInsertId();
	}

	/**
	 * Reads an intent with a locking read.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return PaymentIntent|null The intent, or null when there is none.
	 */
	public function lock( string $uuid ): ?PaymentIntent {
		$this->statements->requireTransaction( __METHOD__ );

		$row = $this->statements->rows( self::LOCK_INTENT, $uuid )[0] ?? null;

		return null === $row ? null : self::intent( $row );
	}

	/**
	 * Reads an intent without locking it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return PaymentIntent|null The intent, or null when there is none.
	 */
	public function find( string $uuid ): ?PaymentIntent {
		$row = $this->statements->rows( self::FIND_INTENT, $uuid )[0] ?? null;

		return null === $row ? null : self::intent( $row );
	}

	/**
	 * Reads when the newest ledger row of an intent that the projection refused was recorded.
	 *
	 * @since 0.2.0
	 *
	 * @param int $intentId The intent.
	 * @return string|null The time, UTC to the microsecond, as the database clock wrote it; null when it has none.
	 */
	public function newestUnappliedOf( int $intentId ): ?string {
		$newest = $this->statements->rows( self::NEWEST_UNAPPLIED_OF_INTENT, $intentId )[0]['newest'] ?? null;

		return null === $newest ? null : (string) $newest;
	}

	/**
	 * Reads when the newest result of an order's payments that moved no money was recorded, without a lock.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order's internal id.
	 * @return string|null The time, UTC to the microsecond, as the database clock wrote it; null when the order's payments have no such result.
	 */
	public function newestAt( int $orderId ): ?string {
		$newest = $this->statements->rows( self::NEWEST_UNAPPLIED, $orderId )[0]['newest'] ?? null;

		return null === $newest ? null : (string) $newest;
	}

	/**
	 * Appends a gateway result to the ledger; a result already recorded is reported, not raised.
	 *
	 * @since 0.1.0
	 *
	 * @param PaymentIntent $intent        The intent the result is about, locked.
	 * @param GatewayResult $result        The result.
	 * @param Money         $baseAmount    The result's amount in the order's base currency; zero when it has none.
	 * @param bool          $applied       Whether the result moves the projection.
	 * @param string        $actorType     `user` or `system`.
	 * @param int|null      $actorId       The user on whose authority, or null.
	 * @param string        $correlationId The request's correlation id.
	 * @param string|null   $datedAfter    Optional. A time the row is dated after, by a microsecond at least: the order's last
	 *                                     clearance, for a row parked for a person; null for the clock alone. Default null.
	 * @return int|null The row's id; null when the result's provider, object, operation and outcome were recorded before.
	 */
	public function appendResult( PaymentIntent $intent, GatewayResult $result, Money $baseAmount, bool $applied, string $actorType, ?int $actorId, string $correlationId, ?string $datedAfter = null ): ?int {
		$this->statements->requireTransaction( __METHOD__ );

		$settlement = $result->settlement;

		try {
			$this->statements->execute(
				self::INSERT_TRANSACTION,
				$this->ids->generate(),
				$intent->id,
				$intent->orderId,
				$result->operation->value,
				$result->amount->minorUnits(),
				$result->amount->currency()->code(),
				$intent->conversionContextId,
				$baseAmount->currency()->code(),
				$baseAmount->minorUnits(),
				// The provider's settlement, when it reported one: the flag makes the amounts NULL otherwise.
				null === $settlement ? '' : $settlement->amount->currency()->code(),
				null === $settlement ? 0 : 1,
				null === $settlement ? 0 : $settlement->amount->minorUnits(),
				null === $settlement ? '' : $settlement->rate->toString(),
				null === $settlement ? 0 : 1,
				null === $settlement ? 0 : $settlement->fee->minorUnits(),
				null === $settlement ? '' : $settlement->source,
				$result->provider,
				$result->providerObjectId ?? '',
				$result->outcome->value,
				$applied ? 1 : 0,
				$result->errorCode ?? '',
				$actorType,
				$actorId ?? 0,
				$correlationId,
				$datedAfter ?? MysqlRefundRepository::NEVER_RECONCILED
			);
		} catch ( DuplicateKey $recorded ) {
			// The claim: this provider object's outcome for this operation has a row already.
			return null;
		}

		return $this->statements->lastInsertId();
	}

	/**
	 * Reads the row a result was first recorded in.
	 *
	 * @since 0.1.0
	 *
	 * @param GatewayResult $result The result.
	 * @return int|null The row's id, or null when the result has no row.
	 */
	public function findResult( GatewayResult $result ): ?int {
		if ( null === $result->providerObjectId ) {
			return null;
		}

		$row = $this->statements->rows( self::FIND_TRANSACTION, $result->provider, $result->providerObjectId, $result->operation->value, $result->outcome->value )[0] ?? null;

		return null === $row ? null : (int) $row['id'];
	}

	/**
	 * Applies an approval to its intent, by its operation.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Applies a void, with its reason.
	 *
	 * @throws \InvalidArgumentException For a void given no reason, before any statement.
	 *
	 * @param PaymentIntent   $intent     The intent, locked.
	 * @param GatewayResult   $result     The approval.
	 * @param Money           $baseAmount The amount in the order's base currency, which the intent's base currency must be.
	 * @param VoidReason|null $voidReason Optional. Why a void was asked for; required for a void. Default null.
	 * @return bool True when the intent changed; false when its state or its amounts refused the operation.
	 */
	public function applyApproval( PaymentIntent $intent, GatewayResult $result, Money $baseAmount, ?VoidReason $voidReason = null ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		if ( Operation::Void === $result->operation && null === $voidReason ) {
			throw new \InvalidArgumentException( 'A void is applied with the reason it was asked for.' );
		}

		// The result's currency and the base amount's, the order's base currency: the WHERE clause holds the intent's row to them.
		$amount       = $result->amount->minorUnits();
		$base         = $baseAmount->minorUnits();
		$currency     = $result->amount->currency()->code();
		$baseCurrency = $baseAmount->currency()->code();

		return 1 === match ( $result->operation ) {
			Operation::Authorize => $this->statements->execute( self::APPLY_AUTHORIZE, $amount, $base, $result->providerIntentId ?? '', $intent->id, $currency, $baseCurrency, self::from( IntentStatus::Authorized ) ),
			Operation::Capture   => $this->statements->execute( self::APPLY_CAPTURE, $amount, $base, $intent->id, $currency, $baseCurrency, self::from( IntentStatus::Captured ), $amount ),
			Operation::Refund    => $this->statements->execute( self::APPLY_REFUND, $amount, $amount, $base, $intent->id, $currency, $baseCurrency, self::refundableFrom(), $amount, $amount, $base ),
			Operation::Void      => $this->statements->execute( self::APPLY_VOID, $voidReason->value, $intent->id, $currency, $baseCurrency, self::from( IntentStatus::Voided ) ),
		};
	}

	/**
	 * Fails an intent the gateway declined.
	 *
	 * @since 0.1.0
	 *
	 * @param int $intentId The intent.
	 * @return bool True when the intent changed; false when its state refused it.
	 */
	public function applyDecline( int $intentId ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === $this->statements->execute( self::APPLY_DECLINE, $intentId, self::from( IntentStatus::Failed ) );
	}

	/**
	 * Moves an intent to a state that waits for the customer or the gateway.
	 *
	 * @since 0.1.0
	 *
	 * @throws \InvalidArgumentException For a state that is not one that waits.
	 *
	 * @param int          $intentId         The intent.
	 * @param IntentStatus $to               IntentStatus::RequiresAction or IntentStatus::Processing.
	 * @param string|null  $providerIntentId The provider's reference to the intent.
	 * @param int          $actionSeconds    How long the wait may last, for the customer to act or the gateway to decide.
	 * @return bool True when the intent changed; false when its state refused it.
	 */
	public function await( int $intentId, IntentStatus $to, ?string $providerIntentId, int $actionSeconds ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === match ( $to ) {
			IntentStatus::RequiresAction => $this->statements->execute( self::REQUIRE_ACTION, $providerIntentId ?? '', $actionSeconds, $intentId, self::from( $to ) ),
			IntentStatus::Processing     => $this->statements->execute( self::MARK_PROCESSING, $providerIntentId ?? '', $actionSeconds, $intentId, self::from( $to ) ),
			default                      => throw new \InvalidArgumentException( 'An intent waits only for the customer to act or for the gateway to decide.' ),
		};
	}

	/**
	 * Lists a page of the intents in some states that have not changed for a while, in the order they were created.
	 *
	 * @since 0.1.0
	 *
	 * @param IntentStatus[] $states           The states.
	 * @param int            $olderThanSeconds How long they have not changed, at least, by the database's clock.
	 * @param string         $afterUuid        The uuid of the last intent of the page before, or '' for the first page.
	 * @param int            $limit            The most to list.
	 * @return list<IntentRef> The intents, each with its gateway and mode, its age, and when its wait runs out and
	 *                         whether it had, by the database's clock.
	 *
	 * @phpstan-param list<IntentStatus> $states
	 */
	public function stale( array $states, int $olderThanSeconds, string $afterUuid, int $limit ): array {
		return array_map(
			static fn( array $row ): IntentRef => self::refOf( $row ),
			$this->statements->rows( self::STALE_INTENTS, IntentTransitions::values( $states ), $olderThanSeconds, $afterUuid, $limit )
		);
	}

	/**
	 * Reads one intent as reconciliation sees it, without a lock.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return IntentRef|null The intent, with its gateway and mode, its age, and when its wait runs out and whether it had,
	 *                        by the database's clock; or null when there is none.
	 */
	public function ref( string $uuid ): ?IntentRef {
		$row = $this->statements->rows( self::FIND_INTENT_REF, $uuid )[0] ?? null;

		return null === $row ? null : self::refOf( $row );
	}

	/**
	 * Reads one intent by its gateway's own reference to it, without a lock.
	 *
	 * @since 0.2.0
	 *
	 * @param string $gatewayId        The gateway.
	 * @param string $providerIntentId The gateway's reference to the intent.
	 * @return IntentRef|null The intent, as ref() reads one; or null when no intent of the gateway has the reference.
	 */
	public function findByProvider( string $gatewayId, string $providerIntentId ): ?IntentRef {
		$row = $this->statements->rows( self::FIND_INTENT_BY_PROVIDER, $gatewayId, $providerIntentId )[0] ?? null;

		return null === $row ? null : self::refOf( $row );
	}

	/**
	 * Builds an intent's reference from its row.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $row The row, as STALE_INTENTS, FIND_INTENT_REF and FIND_INTENT_BY_PROVIDER read it.
	 * @return IntentRef The reference.
	 */
	private static function refOf( array $row ): IntentRef {
		return new IntentRef(
			(string) $row['uuid'],
			(int) $row['order_id'],
			(string) $row['gateway_id'],
			Mode::from( (string) $row['mode'] ),
			IntentStatus::from( (string) $row['status'] ),
			null === $row['provider_intent_id'] ? null : (string) $row['provider_intent_id'],
			Money::of( (int) $row['amount_minor'], Currency::of( (string) $row['currency'] ) ),
			(int) $row['age_seconds'],
			null === $row['customer_action_expires_at'] ? null : new \DateTimeImmutable( (string) $row['customer_action_expires_at'], new \DateTimeZone( 'UTC' ) ),
			'1' === (string) $row['expired']
		);
	}

	/**
	 * Counts the open intents per gateway and mode, with one statement for every gateway.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{gateway_id: string, mode: Mode, open: int, waiting: int, waited_seconds: int|null}> The counts.
	 */
	public function openIntents(): array {
		return array_map(
			static fn( array $row ): array => array(
				'gateway_id'     => (string) $row['gateway_id'],
				'mode'           => Mode::from( (string) $row['mode'] ),
				'open'           => (int) $row['open'],
				'waiting'        => (int) $row['waiting'],
				'waited_seconds' => null === $row['waited_seconds'] ? null : (int) $row['waited_seconds'],
			),
			$this->statements->rows( self::OPEN_INTENTS, IntentTransitions::values( IntentStatus::open() ) )
		);
	}

	/**
	 * Records what a person stated of a payment received offline, beside the ledger row of its capture.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException When the ledger row is not there to stand beside, which the caller's transaction rolls back.
	 *
	 * @param int                    $transactionId The ledger row of the capture, appended in this transaction.
	 * @param OfflinePaymentEvidence $evidence      The day the money arrived, its reference and a note.
	 */
	public function insertOfflinePayment( int $transactionId, OfflinePaymentEvidence $evidence ): void {
		$this->statements->requireTransaction( __METHOD__ );

		if ( 1 !== $this->statements->execute( self::INSERT_OFFLINE_PAYMENT, $evidence->receivedOn, $evidence->reference ?? '', $evidence->note ?? '', $transactionId ) ) {
			throw new \LogicException( sprintf( 'The ledger row %d a payment received offline was to be recorded beside is not there.', $transactionId ) );
		}
	}

	/**
	 * Counts a gateway's authorized intents created more than some days ago, by the database clock.
	 *
	 * @since 0.2.0
	 *
	 * @param string $gatewayId The gateway.
	 * @param int    $days      How many days.
	 * @return int How many.
	 */
	public function authorizedOlderThan( string $gatewayId, int $days ): int {
		return (int) ( $this->statements->rows( self::AUTHORIZED_OLDER_THAN, $gatewayId, $days )[0]['waiting'] ?? 0 );
	}

	/**
	 * Reads the gateway an order is paid through: its first intent's. One read.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order's internal id.
	 * @return string|null The gateway's id, or null for an order with no intent.
	 */
	public function gatewayOf( int $orderId ): ?string {
		$gateway = $this->statements->rows( self::GATEWAY_OF, $orderId )[0]['gateway_id'] ?? null;

		return null === $gateway ? null : (string) $gateway;
	}

	/**
	 * Reads a page of intents, by id, each with its amounts and what its applied, approved ledger rows add up to.
	 *
	 * @since 0.1.0
	 *
	 * @param int $afterId The last id of the page before, or 0 for the first page.
	 * @param int $limit   The most intents to read.
	 * @return list<array{id: int, uuid: string, amounts: array<string, int>, sums: array<string, int>}> The intents: each amount and its ledger sum, by column without `_minor`.
	 */
	public function intentLedger( int $afterId, int $limit ): array {
		$columns = array( 'authorized', 'captured', 'refunded', 'base_authorized', 'base_captured', 'base_refunded' );

		return array_map(
			static function ( array $row ) use ( $columns ): array {
				$amounts = array();
				$sums    = array();

				foreach ( $columns as $column ) {
					$amounts[ $column ] = (int) $row[ $column . '_minor' ];
					$sums[ $column ]    = (int) $row[ $column . '_sum' ];
				}

				return array(
					'id'      => (int) $row['id'],
					'uuid'    => (string) $row['uuid'],
					'amounts' => $amounts,
					'sums'    => $sums,
				);
			},
			$this->statements->rows( self::INTENT_LEDGER, $afterId, $limit )
		);
	}

	/**
	 * Lists the ledger rows of some orders the projection refused; reads nothing for no order.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Of some orders only.
	 *
	 * @param int[] $orderIds The orders, such as those flagged for a person.
	 * @param int   $limit    The most rows to list.
	 * @return list<array{uuid: string, operation: string, intent_uuid: string}> The rows, oldest first.
	 *
	 * @phpstan-param list<int> $orderIds
	 */
	public function unappliedResults( array $orderIds, int $limit ): array {
		if ( array() === $orderIds ) {
			return array();
		}

		return array_map(
			static fn( array $row ): array => array(
				'uuid'        => (string) $row['uuid'],
				'operation'   => (string) $row['operation'],
				'intent_uuid' => (string) $row['intent_uuid'],
			),
			$this->statements->rows( self::UNAPPLIED_RESULTS, $orderIds, $limit )
		);
	}

	/**
	 * Lists the refund claims still claimed longer after they were made than a call to the gateway may take.
	 *
	 * @since 0.1.0
	 *
	 * @param int $olderThanSeconds How long ago a claim must have been made.
	 * @param int $limit            The most claims to list.
	 * @return list<array{uuid: string, intent_uuid: string, amount: int, currency: string, age_seconds: int}> The claims, oldest first.
	 */
	public function unsettledRefundClaims( int $olderThanSeconds, int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'uuid'        => (string) $row['uuid'],
				'intent_uuid' => (string) $row['intent_uuid'],
				'amount'      => (int) $row['amount_minor'],
				'currency'    => (string) $row['currency'],
				'age_seconds' => (int) $row['age_seconds'],
			),
			$this->statements->rows( self::UNSETTLED_REFUND_CLAIMS, $olderThanSeconds, $limit )
		);
	}

	/**
	 * Lists the refund claims left for a person that name no ledger row: what the gateway did with each is not known.
	 *
	 * @since 0.1.0
	 *
	 * @param int $limit The most claims to list.
	 * @return list<array{uuid: string, intent_uuid: string, amount: int, currency: string}> The claims, oldest first.
	 */
	public function unrecordedRefundClaims( int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'uuid'        => (string) $row['uuid'],
				'intent_uuid' => (string) $row['intent_uuid'],
				'amount'      => (int) $row['amount_minor'],
				'currency'    => (string) $row['currency'],
			),
			$this->statements->rows( self::UNRECORDED_REFUND_CLAIMS, $limit )
		);
	}

	/**
	 * Adds up some orders' intents, in both currencies.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $orderIds The orders.
	 * @return array<int, array<string, int>> By order id, the sums by column: authorized, captured, refunded and their base twins. An order with no intent is absent.
	 *
	 * @phpstan-param list<int> $orderIds
	 */
	public function orderSums( array $orderIds ): array {
		$sums = array();

		foreach ( $this->statements->rows( self::ORDER_SUMS, $orderIds ) as $row ) {
			$sums[ (int) $row['order_id'] ] = array(
				'authorized'      => (int) $row['authorized_sum'],
				'captured'        => (int) $row['captured_sum'],
				'refunded'        => (int) $row['refunded_sum'],
				'base_authorized' => (int) $row['base_authorized_sum'],
				'base_captured'   => (int) $row['base_captured_sum'],
				'base_refunded'   => (int) $row['base_refunded_sum'],
			);
		}

		return $sums;
	}

	/**
	 * Reads a page of refunds, by id, each with the tax and the lines' net it states and what its components and its lines add up to.
	 *
	 * @since 0.1.0
	 *
	 * @param int $afterId The last id of the page before, or 0 for the first page.
	 * @param int $limit   The most refunds to read.
	 * @return list<array{id: int, uuid: string, amounts: array<string, int>, sums: array<string, int>}> The refunds: by figure, `tax`, `lines_net` and their base twins, as stated and as added up.
	 */
	public function refundSums( int $afterId, int $limit ): array {
		$figures = array( 'tax', 'base_tax', 'lines_net', 'base_lines_net' );

		return array_map(
			static function ( array $row ) use ( $figures ): array {
				$amounts = array();
				$sums    = array();

				foreach ( $figures as $figure ) {
					$amounts[ $figure ] = (int) $row[ $figure ];
					$sums[ $figure ]    = (int) $row[ $figure . '_sum' ];
				}

				return array(
					'id'      => (int) $row['id'],
					'uuid'    => (string) $row['uuid'],
					'amounts' => $amounts,
					'sums'    => $sums,
				);
			},
			$this->statements->rows( self::REFUND_SUMS, $afterId, $limit )
		);
	}

	/**
	 * Adds up the units the refunds returned of some order lines.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $lineIds The order lines.
	 * @return array<int, int> The units, by order line id; a line with none is absent.
	 *
	 * @phpstan-param list<int> $lineIds
	 */
	public function refundedUnits( array $lineIds ): array {
		$units = array();

		foreach ( array() === $lineIds ? array() : $this->statements->rows( self::REFUNDED_UNITS, $lineIds ) as $row ) {
			$units[ (int) $row['order_line_id'] ] = (int) $row['quantity'];
		}

		return $units;
	}

	/**
	 * Returns the IN list of the states a target may be entered from.
	 *
	 * @since 0.1.0
	 *
	 * @param IntentStatus $to The target.
	 * @return list<string> The states, as values.
	 */
	private static function from( IntentStatus $to ): array {
		return IntentTransitions::values( IntentTransitions::allowedFrom( $to ) );
	}

	/**
	 * Returns the IN list of the states a refund may apply to: those both of its targets may be entered from.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> The states, as values.
	 */
	private static function refundableFrom(): array {
		return array_values( array_intersect( self::from( IntentStatus::PartiallyRefunded ), self::from( IntentStatus::Refunded ) ) );
	}

	/**
	 * Builds an intent from its row.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return PaymentIntent The intent.
	 */
	private static function intent( array $row ): PaymentIntent {
		$currency = Currency::of( (string) $row['currency'] );
		$money    = static fn( mixed $minor ): Money => Money::of( (int) $minor, $currency );

		return new PaymentIntent(
			(int) $row['id'],
			(string) $row['uuid'],
			(int) $row['order_id'],
			(string) $row['gateway_id'],
			Mode::from( (string) $row['mode'] ),
			IntentStatus::from( (string) $row['status'] ),
			$money( $row['amount_minor'] ),
			Money::of( (int) $row['base_amount_minor'], Currency::of( (string) $row['base_currency'] ) ),
			(int) $row['conversion_context_id'],
			$money( $row['authorized_minor'] ),
			$money( $row['captured_minor'] ),
			$money( $row['refunded_minor'] ),
			null === $row['provider_intent_id'] ? null : (string) $row['provider_intent_id'],
			new \DateTimeImmutable( (string) $row['created_at'], new \DateTimeZone( 'UTC' ) )
		);
	}
}
