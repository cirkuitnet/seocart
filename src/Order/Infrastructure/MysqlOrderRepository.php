<?php
/**
 * MysqlOrderRepository: every statement of the order tables, over the plugin's Database
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Order\Infrastructure;

use SEOCart\Order\Domain\AccessKeys;
use SEOCart\Order\Domain\AmountBasis;
use SEOCart\Order\Domain\ClaimableOrder;
use SEOCart\Order\Domain\FulfillmentStatus;
use SEOCart\Order\Domain\LineOption;
use SEOCart\Order\Domain\LockedOrder;
use SEOCart\Order\Domain\Machine;
use SEOCart\Order\Domain\OrderStockLines;
use SEOCart\Order\Domain\NewOrder;
use SEOCart\Order\Domain\NewTaxComponent;
use SEOCart\Order\Domain\OrderAccess;
use SEOCart\Order\Domain\OrderChannel;
use SEOCart\Order\Domain\OrderDisplay;
use SEOCart\Order\Domain\OrderLineView;
use SEOCart\Order\Domain\OrderRepository;
use SEOCart\Order\Domain\OrderStatus;
use SEOCart\Order\Domain\OrderSummary;
use SEOCart\Order\Domain\OrderView;
use SEOCart\Order\Domain\PaymentDelta;
use SEOCart\Order\Domain\PaymentStatus;
use SEOCart\Order\Domain\RefundableLine;
use SEOCart\Order\Domain\RefundableOrder;
use SEOCart\Order\Domain\RefundedUnits;
use SEOCart\Order\Domain\StoredAmount;
use SEOCart\Order\Domain\StoredTaxComponent;
use SEOCart\Support\Address;
use SEOCart\Support\Currency;
use SEOCart\Support\DisplayTotals;
use SEOCart\Support\IdGenerator;
use SEOCart\Support\Locale;
use SEOCart\Support\Money;
use SEOCart\Support\TaxedMoney;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a broken invariant to the developer; they are never HTML.

/**
 * The order repository on MySQL: the one class that sends SQL to the order tables.
 *
 * Owns one fact: the text of every order statement, as public constants, so a concurrency test
 * sends exactly the statement this class sends, and a test can read from the constants alone that
 * no statement changes an append-only table or names another module's table.
 *
 * Every figure it writes is copied from the document; it adds nothing up. A single-row insert is
 * written in the `INSERT ... SET` form, each column beside its value. A multi-row insert is one
 * statement whatever the number of rows, followed, for lines and adjustments, by one read of the
 * ids they were given; so placing an order costs the same number of statements for one line as
 * for a hundred. Nullable values travel as 0 or '' and become NULL in the statement, since wpdb
 * has no placeholder for NULL; no id is 0, and no nullable text is empty.
 *
 * A status changes only through TRANSITION, whose WHERE clause lists the statuses the registry
 * allows the target to be entered from; the payment projection changes only through
 * RECORD_PAYMENT. No other statement writes either. MARK_UNRECONCILED raises the flag that brings
 * a person to an order a payment did not match; only CLEAR_UNRECONCILED lowers it, when a person
 * says the money is reconciled. A line's refunded
 * quantity moves only through ADD_REFUNDED_QUANTITIES, which a refund sends for all its lines
 * at once.
 *
 * @since 0.1.0
 */
final class MysqlOrderRepository implements OrderRepository {

	/**
	 * The order row, in its first status; the access key expires the given seconds after placed_at, both by the database clock.
	 *
	 * 0 stands for no fulfilment location, and -1 for no transfer's days: 0 days is a value.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The fulfilment location and the days a transfer adds. The totals' rows with tax.
	 *
	 * @var string
	 */
	public const INSERT_ORDER = 'INSERT INTO {orders} SET uuid = %s, order_number = %s, channel = %s, actor_type = %s, actor_id = NULLIF( %d, 0 ), '
		. 'status = %s, customer_id = NULLIF( %d, 0 ), email = %s, currency = %s, base_currency = %s, conversion_context_id = %d, '
		. 'locale = %s, market_id = NULLIF( %d, 0 ), fulfilment_location_id = NULLIF( %d, 0 ), transfer_lead_days = NULLIF( %d, -1 ), '
		. "tax_display_mode_snapshot = NULLIF( %s, '' ), cross_zone_policy_snapshot = %s, tax_rounding_mode_snapshot = %s, "
		. 'subtotal_minor = %d, discount_total_minor = %d, shipping_total_minor = %d, fee_total_minor = %d, tax_total_minor = %d, grand_total_minor = %d, due_minor = %d, '
		. 'subtotal_gross_minor = %d, discount_total_gross_minor = %d, shipping_total_gross_minor = %d, fee_total_gross_minor = %d, '
		. 'base_subtotal_minor = %d, base_discount_total_minor = %d, base_shipping_total_minor = %d, base_fee_total_minor = %d, base_tax_total_minor = %d, base_grand_total_minor = %d, '
		. 'base_subtotal_gross_minor = %d, base_discount_total_gross_minor = %d, base_shipping_total_gross_minor = %d, base_fee_total_gross_minor = %d, '
		. "hold_group = NULLIF( %s, '' ), access_key_hash = %s, access_key_expires_at = UTC_TIMESTAMP() + INTERVAL %d SECOND, "
		. "client_ip = NULLIF( %s, '' ), user_agent = NULLIF( %s, '' ), correlation_id = NULLIF( %s, '' ), "
		. 'placed_at = UTC_TIMESTAMP(), created_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6)';

	/**
	 * One line; INSERT_LINES sends it once per line as one statement.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The line before discounts, without tax and with it.
	 *
	 * @var string
	 */
	public const INSERT_LINE = 'INSERT INTO {order_lines} ( order_id, line_uuid, variant_id, product_id, sku_snapshot, title_snapshot, variant_label_snapshot, locale_snapshot, '
		. 'quantity, unit_amount_basis, unit_price_minor, unit_price_gross_minor, unit_compare_at_minor, '
		. 'line_subtotal_minor, line_subtotal_net_minor, line_subtotal_gross_minor, line_discount_minor, line_net_minor, line_tax_minor, line_gross_minor, line_total_minor, currency, base_currency, '
		. 'base_line_net_minor, base_line_discount_minor, base_line_tax_minor, base_line_gross_minor, tax_class_snapshot, is_taxable, price_source, sort_order, created_at ) '
		. "VALUES ( %d, %s, %d, %d, %s, %s, %s, %s, %d, %s, %d, %d, NULLIF( %d, 0 ), %d, %d, %d, %d, %d, %d, %d, %d, %s, %s, %d, %d, %d, %d, NULLIF( %s, '' ), %d, %s, %d, UTC_TIMESTAMP(6) )";

	/**
	 * The ids the order's lines were given, by their uuids: the one read after the lines' insert.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const LINE_IDS = 'SELECT id, line_uuid FROM {order_lines} WHERE order_id = %d ORDER BY sort_order';

	/**
	 * One option of a line.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INSERT_LINE_OPTION = 'INSERT INTO {order_line_options} ( order_line_id, axis_key_snapshot, axis_label_snapshot, value_key_snapshot, value_label_snapshot, locale_snapshot, position ) VALUES ( %d, %s, %s, %s, %s, %s, %d )';

	/**
	 * One adjustment; 0 stands for no line.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INSERT_ADJUSTMENT = 'INSERT INTO {order_adjustments} ( order_id, order_line_id, scope, type, source, label, label_locale, authored_amount_basis, '
		. 'amount_minor, net_minor, tax_minor, gross_minor, currency, base_currency, base_amount_minor, base_net_minor, base_tax_minor, base_gross_minor, '
		. 'calculation_base, tax_class_snapshot, is_taxable, sort_order, created_at ) '
		. "VALUES ( %d, NULLIF( %d, 0 ), %s, %s, %s, %s, %s, %s, %d, %d, %d, %d, %s, %s, %d, %d, %d, %d, NULLIF( %s, '' ), NULLIF( %s, '' ), %d, %d, UTC_TIMESTAMP(6) )";

	/**
	 * The ids the order's adjustments were given, by their positions: the one read after the adjustments' insert.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ADJUSTMENT_IDS = 'SELECT id, sort_order FROM {order_adjustments} WHERE order_id = %d ORDER BY sort_order';

	/**
	 * One tax component of a line or an adjustment; 0 stands for no line, no adjustment and no tax rate.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INSERT_TAX_COMPONENT = 'INSERT INTO {order_tax_components} ( component_uuid, order_id, order_line_id, order_adjustment_id, totals_version, scope, jurisdiction_code, '
		. 'tax_rate_id_snapshot, rate_name_snapshot, rate_micropercent, is_compound, priority, authored_amount_basis, net_minor, tax_minor, gross_minor, currency, '
		. 'base_net_minor, base_tax_minor, base_gross_minor, residual_minor, created_at ) '
		. 'VALUES ( %s, %d, NULLIF( %d, 0 ), NULLIF( %d, 0 ), %d, %s, %s, NULLIF( %d, 0 ), %s, %d, %d, %d, %s, %d, %d, %d, %s, %d, %d, %d, %d, UTC_TIMESTAMP(6) )';

	/**
	 * One address of the order.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const INSERT_ADDRESS = 'INSERT INTO {order_addresses} ( order_id, role, first_name, last_name, company, line1, line2, city, region, postcode, country, phone, email, tax_id ) '
		. 'VALUES ( %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s )';

	/**
	 * One value of a checkout field the order was placed with; the option's label is NULL for a field that is no select.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INSERT_FIELD_VALUE = 'INSERT INTO {order_field_values} ( order_id, field_key, field_source, section, type, label_snapshot, field_value, value_label_snapshot, locale_snapshot, position ) '
		. "VALUES ( %d, %s, %s, %s, %s, %s, %s, NULLIF( %s, '' ), %s, %d )";

	/**
	 * A totals snapshot, as the order's current one.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The totals' rows with tax.
	 *
	 * @var string
	 */
	public const INSERT_TOTALS = 'INSERT INTO {order_totals} SET order_id = %d, version = %d, is_current = 1, currency = %s, base_currency = %s, conversion_context_id = %d, '
		. 'subtotal_minor = %d, discount_total_minor = %d, shipping_total_minor = %d, fee_total_minor = %d, tax_total_minor = %d, grand_total_minor = %d, '
		. 'subtotal_gross_minor = %d, discount_total_gross_minor = %d, shipping_total_gross_minor = %d, fee_total_gross_minor = %d, '
		. 'base_subtotal_minor = %d, base_discount_total_minor = %d, base_shipping_total_minor = %d, base_fee_total_minor = %d, base_tax_total_minor = %d, base_grand_total_minor = %d, '
		. 'base_subtotal_gross_minor = %d, base_discount_total_gross_minor = %d, base_shipping_total_gross_minor = %d, base_fee_total_gross_minor = %d, '
		. "tax_rounding_mode = %s, price_entry_mode = %s, cross_zone_policy = %s, tax_display_mode = NULLIF( %s, '' ), market_id = NULLIF( %d, 0 ), "
		. 'locale = %s, rate_version = NULLIF( %d, 0 ), trace_json = %s, created_at = UTC_TIMESTAMP(6)';

	/**
	 * Points the order at its current totals snapshot.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SET_CURRENT_TOTALS = 'UPDATE {orders} SET current_totals_id = %d WHERE id = %d';

	/**
	 * An order event; 0 stands for no actor, and an empty string for no correlation id.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPEND_EVENT = "INSERT INTO {order_events} SET order_id = %d, machine = %s, from_status = %s, to_status = %s, reason = %s, actor_type = %s, actor_id = NULLIF( %d, 0 ), correlation_id = NULLIF( %s, '' ), created_at = UTC_TIMESTAMP(6)";

	/**
	 * An event of one of the order's machines that changes no status, with what it records by its uuid: from and to are that machine's status the order row has, by the primary key.
	 *
	 * The machine's status column is named twice, by an identifier placeholder each time
	 * (Machine::statusColumn()). The order is locked by the caller's transaction, so the status
	 * copied is current. 0 stands for no actor, and an empty string for no correlation id.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const APPEND_AUDIT = 'INSERT INTO {order_events} ( order_id, machine, from_status, to_status, reason, reference, actor_type, actor_id, correlation_id, created_at ) '
		. "SELECT id, %s, %i, %i, %s, %s, %s, NULLIF( %d, 0 ), NULLIF( %s, '' ), UTC_TIMESTAMP(6) FROM {orders} WHERE id = %d";

	/**
	 * The order's lock: a locking read of what a transition, an acceptance and a payment decide from, with the order's last clearance, which money kept for a person is dated after.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The order's last clearance.
	 *
	 * @var string
	 */
	public const LOCK = 'SELECT id, uuid, order_number, channel, status, payment_status, currency, base_currency, grand_total_minor, authorized_minor, paid_minor, refunded_minor, due_minor, '
		. 'base_grand_total_minor, base_authorized_minor, base_paid_minor, base_refunded_minor, customer_id, actor_type, actor_id, hold_group, money_reconciled_at FROM {orders} WHERE id = %d FOR UPDATE';

	/**
	 * The transition: only from a status the registry lists for the target, and, for a status that claims payment, only while the payment status is settled.
	 *
	 * The first list is the registry's allowedFrom( to ), the %d is 1 when the target claims
	 * payment, and the second list is PaymentStatus::settled().
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const TRANSITION = 'UPDATE {orders} SET status = %s, updated_at = UTC_TIMESTAMP(6) WHERE id = %d AND status IN ({list}) AND ( %d = 0 OR payment_status IN ({list}) )';

	/**
	 * The payment projection: moves the order's amounts by a payment's, and writes the payment status.
	 *
	 * Every amount moves by its delta, the amount due included: it starts as the amount due the
	 * calculation produced, which another tender may have made less than the grand total, so it is
	 * never recomputed from the total. The WHERE clause refuses an order in other currencies, and
	 * any change that would authorize or capture more than the grand total, or refund more than was
	 * captured, in either currency, or leave less than nothing due. MySQL evaluates a single-table
	 * UPDATE's assignments from left to right and a later one reads the new value, so each
	 * assignment reads only its own column. `updated_at` always moves forward, so one affected row
	 * means the WHERE clause matched even when the amounts and the status stay as they were.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const RECORD_PAYMENT = 'UPDATE {orders} SET due_minor = due_minor - %d + %d, '
		. 'authorized_minor = authorized_minor + %d, paid_minor = paid_minor + %d, refunded_minor = refunded_minor + %d, '
		. 'base_authorized_minor = base_authorized_minor + %d, base_paid_minor = base_paid_minor + %d, base_refunded_minor = base_refunded_minor + %d, '
		. 'payment_status = %s, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) '
		. 'WHERE id = %d AND currency = %s AND base_currency = %s '
		. 'AND authorized_minor + %d <= grand_total_minor AND paid_minor + %d <= grand_total_minor AND refunded_minor + %d <= paid_minor + %d '
		. 'AND base_authorized_minor + %d <= base_grand_total_minor AND base_paid_minor + %d <= base_grand_total_minor AND base_refunded_minor + %d <= base_paid_minor + %d '
		. 'AND due_minor - %d + %d >= 0';

	/**
	 * Flags the order as holding money a person must reconcile; `updated_at` moves forward, so a found order is one affected row even when it was flagged before.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MARK_UNRECONCILED = 'UPDATE {orders} SET has_unreconciled_money = 1, updated_at = GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND ) WHERE id = %d';

	/**
	 * The order's lock, by the `uuid` key, taken before a clearance reads the money it clears: the order's id, and whether it is flagged.
	 *
	 * Every writer of money a person must reconcile holds the order's lock while it writes the
	 * ledger row and raises the flag, so under this lock no more such money lands for the order
	 * until the clearance commits.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const LOCK_RECONCILIATION = 'SELECT id, has_unreconciled_money FROM {orders} WHERE uuid = %s FOR UPDATE';

	/**
	 * When a clearance is dated, by the database clock: after the order's row last changed and after the newest money it clears, each by a microsecond at least.
	 *
	 * Its one value is the newest money's time, read under the order's lock. The row's own time
	 * would not do alone: a database clock that stepped back between a ledger row and the flag
	 * raised for it leaves `updated_at` earlier than the row, which would then still hold the
	 * payment's refunds back once the flag is down, with nothing flagged for a person to clear.
	 * The clock is read after the order's lock was taken, so it is no older than the money either.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const CLEARANCE = 'GREATEST( UTC_TIMESTAMP(6), updated_at + INTERVAL 1 MICROSECOND, CAST( %s AS DATETIME(6) ) + INTERVAL 1 MICROSECOND )';

	/**
	 * The newest money's time for an order whose payments have none: older than any row's, so the clearance is dated by the row and the clock.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const NO_MONEY = '1970-01-01 00:00:00.000000';

	/**
	 * Lowers the flag of an order holding money a person must reconcile, by the `uuid` key, only while it is raised: when, by the database clock, and why.
	 *
	 * The clearance and the row's new `updated_at` are each written by CLEARANCE itself, never one
	 * read from the other: MySQL assigns from left to right and MariaDB, with
	 * SIMULTANEOUS_ASSIGNMENT, from the row as it was, and both read the same `updated_at` here,
	 * the one before this statement, so the two values are the same.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLEAR_UNRECONCILED = 'UPDATE {orders} SET has_unreconciled_money = 0, money_reconciled_at = ' . self::CLEARANCE . ', '
		. 'money_reconciliation_note = %s, updated_at = ' . self::CLEARANCE . ' WHERE uuid = %s AND has_unreconciled_money = 1';

	/**
	 * Whether an order holds money a person must reconcile, and when a person last cleared it, by the `uuid` key.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const RECONCILIATION = 'SELECT id, has_unreconciled_money, money_reconciled_at FROM {orders} WHERE uuid = %s';

	/**
	 * A page of orders' payment amounts, with each order's grand total and age by the database clock, by the primary key, after the last id of the page before.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAYMENT_AMOUNTS = 'SELECT id, uuid, grand_total_minor, TIMESTAMPDIFF( SECOND, created_at, UTC_TIMESTAMP() ) AS age_seconds, authorized_minor, paid_minor, refunded_minor, '
		. 'base_authorized_minor, base_paid_minor, base_refunded_minor FROM {orders} WHERE id > %d ORDER BY id LIMIT %d';

	/**
	 * A page of the orders in a status, placed before a time by the database clock, whose grand total is zero, by the primary key after the last id of the page before.
	 *
	 * For the orders still pending payment with nothing to pay: on the `status_created` key, which
	 * holds only the few orders pending payment, each read once, filtered by its total and put in id
	 * order. The `%s` is the status.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NOTHING_DUE_IN_STATUS = 'SELECT id FROM {orders} WHERE status = %s AND created_at <= UTC_TIMESTAMP(6) - INTERVAL %d SECOND AND grand_total_minor = 0 AND id > %d ORDER BY id LIMIT %d';

	/**
	 * The first orders flagged as holding money a person must reconcile, in id order, on the `unreconciled` key.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const UNRECONCILED = 'SELECT id, uuid FROM {orders} WHERE has_unreconciled_money = 1 ORDER BY id LIMIT %d';

	/**
	 * The first orders, in id order, that point at no totals snapshot, or at another than the one marked current.
	 *
	 * The current snapshot is found on the `order_current` key, one per order at most.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CURRENT_TOTALS_DRIFT = 'SELECT o.id, o.uuid, o.current_totals_id, t.id AS current_id FROM {orders} o LEFT JOIN {order_totals} t ON t.order_id = o.id AND t.is_current = 1 '
		. 'WHERE o.current_totals_id IS NULL OR t.id IS NULL OR o.current_totals_id <> t.id ORDER BY o.id LIMIT %d';

	/**
	 * The order row a storefront shows, by uuid.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The mode the order was shown in, and its rows with tax.
	 *
	 * @var string
	 */
	public const FIND_ORDER = 'SELECT id, uuid, order_number, status, payment_status, fulfillment_status, channel, currency, locale, email, customer_id, '
		. 'subtotal_minor, discount_total_minor, shipping_total_minor, fee_total_minor, tax_total_minor, grand_total_minor, paid_minor, refunded_minor, due_minor, placed_at, transfer_lead_days, '
		. 'tax_display_mode_snapshot, subtotal_gross_minor, discount_total_gross_minor, shipping_total_gross_minor, fee_total_gross_minor '
		. 'FROM {orders} WHERE uuid = %s';

	/**
	 * The order's lines, from their snapshots, in their order.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The line before discounts, without tax and with it.
	 *
	 * @var string
	 */
	public const FIND_LINES = 'SELECT id, line_uuid, sku_snapshot, title_snapshot, variant_label_snapshot, quantity, unit_amount_basis, unit_price_minor, '
		. 'line_subtotal_minor, line_subtotal_net_minor, line_subtotal_gross_minor, line_discount_minor, line_net_minor, line_tax_minor, line_gross_minor, line_total_minor '
		. 'FROM {order_lines} WHERE order_id = %d ORDER BY sort_order';

	/**
	 * Every option of the order's lines, in the lines' order and then the options'.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_LINE_OPTIONS = 'SELECT o.order_line_id, o.axis_key_snapshot, o.axis_label_snapshot, o.value_key_snapshot, o.value_label_snapshot '
		. 'FROM {order_lines} l JOIN {order_line_options} o ON o.order_line_id = l.id WHERE l.order_id = %d ORDER BY l.sort_order, o.position';

	/**
	 * The order's addresses.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_ADDRESSES = 'SELECT role, first_name, last_name, company, line1, line2, city, region, postcode, country, phone, email, tax_id FROM {order_addresses} WHERE order_id = %d';

	/**
	 * Whether an order's access key has expired, as every read that judges a key selects it: by the database clock, an order without a key counting as expired.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const KEY_EXPIRED = 'COALESCE( access_key_expires_at <= UTC_TIMESTAMP(), 1 ) AS key_expired';

	/**
	 * What an access check compares, by uuid; whether the key expired is decided by the database clock, and an order without a key counts as expired.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_FOR_ACCESS = 'SELECT uuid, customer_id, access_key_hash, ' . self::KEY_EXPIRED . ' FROM {orders} WHERE uuid = %s';

	/**
	 * What a claim of a guest's order judges, by uuid: the order's id, its customer, who placed it and the address it was placed with, and its key as an access check judges it.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FIND_FOR_CLAIM = 'SELECT id, customer_id, actor_id, email, access_key_hash, ' . self::KEY_EXPIRED . ' FROM {orders} WHERE uuid = %s';

	/**
	 * A guest's order made a customer's, by the primary key, only while it has no customer: of two claims at once, one changes the row.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLAIM = 'UPDATE {orders} SET customer_id = %d, updated_at = UTC_TIMESTAMP(6) WHERE id = %d AND customer_id IS NULL';

	/**
	 * A page of a customer's orders, newest first, by the `customer` key; the declined attempts left out.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const OWN_ORDERS = 'SELECT uuid, order_number, placed_at, status, payment_status, fulfillment_status, currency, grand_total_minor FROM {orders} WHERE customer_id = %d AND status <> %s ORDER BY id DESC LIMIT %d, %d';

	/**
	 * The order a refund is worked out for, by uuid, with the version of its current totals, what its tax components are read at, and when a person last cleared its unreconciled money.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 When a person last cleared the order's unreconciled money.
	 *
	 * @var string
	 */
	public const FIND_REFUNDABLE_ORDER = 'SELECT o.id, o.uuid, o.currency, o.base_currency, o.conversion_context_id, o.money_reconciled_at, t.version AS totals_version '
		. 'FROM {orders} o JOIN {order_totals} t ON t.id = o.current_totals_id WHERE o.uuid = %s';

	/**
	 * The lines a refund asks for, by uuid, on the `(order_id, line_uuid)` key: units sold and refunded, and the stored amount after discounts.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_REFUNDABLE_LINES = 'SELECT id, line_uuid, quantity, refunded_quantity, unit_amount_basis, line_net_minor, line_tax_minor, line_gross_minor, '
		. 'base_line_net_minor, base_line_tax_minor, base_line_gross_minor FROM {order_lines} WHERE order_id = %d AND line_uuid IN ({list})';

	/**
	 * The order's shipping adjustments, added up by the database: the shipping and any discount of it.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SHIPPING_TOTALS = 'SELECT COUNT(*) AS adjustments, COALESCE( SUM( net_minor ), 0 ) AS net_minor, COALESCE( SUM( tax_minor ), 0 ) AS tax_minor, '
		. 'COALESCE( SUM( gross_minor ), 0 ) AS gross_minor, COALESCE( SUM( base_net_minor ), 0 ) AS base_net_minor, COALESCE( SUM( base_tax_minor ), 0 ) AS base_tax_minor, '
		. 'COALESCE( SUM( base_gross_minor ), 0 ) AS base_gross_minor FROM {order_adjustments} WHERE order_id = %d AND scope = %s';

	/**
	 * The tax components of some lines, and of the shipping when its scope is given, at one totals version, on the `order_version` key.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIND_REFUNDABLE_COMPONENTS = 'SELECT c.id, c.order_line_id, c.authored_amount_basis, c.net_minor, c.tax_minor, c.gross_minor, c.base_net_minor, c.base_tax_minor, c.base_gross_minor '
		. 'FROM {order_tax_components} c LEFT JOIN {order_adjustments} a ON a.id = c.order_adjustment_id '
		. 'WHERE c.order_id = %d AND c.totals_version = %d AND ( c.order_line_id IN ({list}) OR a.scope = %s ) ORDER BY c.id';

	/**
	 * A refund's units, added to its lines' refunded quantities: each line only while it has the refunded quantity the refund was worked out from, and never past the units sold.
	 *
	 * The derived row is one line's; it is repeated once per line, so the whole refund is one
	 * statement, and the caller compares the rows affected with the lines it sent.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ADD_REFUNDED_QUANTITIES = 'UPDATE {order_lines} order_line JOIN ( SELECT %d AS id, %d AS quantity, %d AS refunded_before ) AS asked ON asked.id = order_line.id '
		. 'SET order_line.refunded_quantity = order_line.refunded_quantity + asked.quantity '
		. 'WHERE order_line.order_id = %d AND order_line.refunded_quantity = asked.refunded_before AND order_line.refunded_quantity + asked.quantity <= order_line.quantity';

	/**
	 * A page of order lines' refunded quantities, by the primary key, after the last id of the page before.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REFUNDED_QUANTITIES = 'SELECT id, line_uuid, refunded_quantity FROM {order_lines} WHERE id > %d ORDER BY id LIMIT %d';

	/**
	 * What each of an order's lines sells: its id, its variant and its units, by variant, for the stock it is allocated; with the order's market and the location it is fulfilled from, by its primary key.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Reads the order's market and fulfilment location in the same statement.
	 *
	 * @var string
	 */
	public const STOCK_LINES = 'SELECT l.id, l.variant_id, l.quantity, o.market_id, o.fulfilment_location_id FROM {orders} o JOIN {order_lines} l ON l.order_id = o.id '
		. 'WHERE o.id = %d ORDER BY l.variant_id, l.id';

	/**
	 * An order's public identifier, status and payment status, and when a person last cleared its unreconciled money, by its internal id: a plain read, which locks nothing.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Reads the payment status and the clearance too.
	 *
	 * @var string
	 */
	public const STATUS_OF = 'SELECT uuid, status, payment_status, money_reconciled_at, customer_id, actor_id FROM {orders} WHERE id = %d';

	/**
	 * An order's internal id, by its public identifier.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ORDER_ID = 'SELECT id FROM {orders} WHERE uuid = %s';

	/**
	 * The checkout field values of a list of orders, each order's in the order the form showed their fields.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FIELD_VALUES_OF = 'SELECT order_id, field_key, field_source, section, type, label_snapshot, field_value, value_label_snapshot, locale_snapshot FROM {order_field_values} WHERE order_id IN ({list}) ORDER BY order_id, position';

	/**
	 * Whether any order is fulfilled from a location, on the `fulfilment_location` key: what a location's deletion asks.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ORDERS_AT_LOCATION = 'SELECT EXISTS ( SELECT 1 FROM {orders} WHERE fulfilment_location_id = %d ) AS fulfilled';

	/**
	 * The location each of some orders is fulfilled from, by the primary key: what doctor compares an order's allocations with.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FULFILMENT_LOCATIONS_OF = 'SELECT id, fulfilment_location_id FROM {orders} WHERE id IN ({list})';

	/**
	 * The scope of a line's tax component.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const LINE_SCOPE = 'line';

	/**
	 * The scope of an adjustment's tax component.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ADJUSTMENT_SCOPE = 'adjustment';

	/**
	 * The scope of a shipping adjustment, the shipping's discounts included.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SHIPPING_ADJUSTMENTS = 'shipping';

	/**
	 * The role of the billing address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BILLING = 'billing';

	/**
	 * The role of the shipping address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SHIPPING = 'shipping';

	/**
	 * A UUID in its canonical, lower-case form: nothing else names an order.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

	/**
	 * Sends the statements.
	 *
	 * @since 0.1.0
	 *
	 * @var OrderStatements
	 */
	private OrderStatements $statements;

	/**
	 * Mints the uuids of the lines and tax components it writes.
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
	 * @param OrderStatements $statements Sends the statements.
	 * @param IdGenerator     $ids        Mints the uuids of the lines and tax components it writes.
	 */
	public function __construct( OrderStatements $statements, IdGenerator $ids ) {
		$this->statements = $statements;
		$this->ids        = $ids;
	}

	/**
	 * Inserts the order row, with its totals copied from the document.
	 *
	 * @since 0.1.0
	 *
	 * @param NewOrder    $order               The document.
	 * @param string      $uuid                The order's public identifier.
	 * @param string      $orderNumber         Its number.
	 * @param OrderStatus $status              The status it starts in.
	 * @param int         $conversionContextId The frozen rate it is placed at.
	 * @param string      $accessKeyHash       The hash of its access key.
	 * @param string      $actorType           `user` or `system`.
	 * @param int|null    $actorId             The user who places it, or null.
	 * @param string      $correlationId       The request's correlation id.
	 * @return int The order's id.
	 */
	public function insertOrder( NewOrder $order, string $uuid, string $orderNumber, OrderStatus $status, int $conversionContextId, string $accessKeyHash, string $actorType, ?int $actorId, string $correlationId ): int {
		$this->statements->requireTransaction( __METHOD__ );

		$totals = $order->totals;

		// The statement reads -1 as no transfer's days, since 0 days is a value.
		$leadDays = $order->transferLeadDays ?? -1;

		$this->statements->execute(
			self::INSERT_ORDER,
			$uuid,
			$orderNumber,
			$order->channel->value,
			$actorType,
			$actorId ?? 0,
			$status->value,
			$order->customerId ?? 0,
			$order->email,
			$order->currency()->code(),
			$order->baseCurrency()->code(),
			$conversionContextId,
			$order->locale->toString(),
			$order->marketId ?? 0,
			$order->fulfilmentLocationId ?? 0,
			$leadDays,
			$totals->taxDisplayMode ?? '',
			$totals->crossZonePolicy,
			$totals->taxRoundingMode,
			...self::minorUnits( ...$totals->amounts() ),
			...self::minorUnits( ...$totals->baseAmounts() ),
			...array(
				$order->holdGroup ?? '',
				$accessKeyHash,
				AccessKeys::LIFETIME_SECONDS,
				$order->clientIp ?? '',
				$order->userAgent ?? '',
				$correlationId,
			)
		);

		return $this->statements->lastInsertId();
	}

	/**
	 * Inserts the order's lines in one statement, then reads their ids back.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException When a line written is not read back.
	 *
	 * @param int      $orderId The order.
	 * @param NewOrder $order   The document.
	 * @return array<string, int> Each line's id, by its key.
	 */
	public function insertLines( int $orderId, NewOrder $order ): array {
		$this->statements->requireTransaction( __METHOD__ );

		$uuids = array();
		$rows  = array();

		foreach ( $order->lines as $position => $line ) {
			$uuids[ $line->key ] = $this->ids->generate();

			$rows[] = array(
				$orderId,
				$uuids[ $line->key ],
				$line->variantId,
				$line->productId,
				$line->sku,
				$line->title,
				$line->variantLabel,
				$order->locale->toString(),
				$line->quantity,
				$line->unitAmountBasis->value,
				$line->unitPrice->minorUnits(),
				$line->unitPriceGross->minorUnits(),
				null === $line->unitCompareAt ? 0 : $line->unitCompareAt->minorUnits(),
				$line->lineSubtotal->minorUnits(),
				$line->lineSubtotalNet->minorUnits(),
				$line->lineSubtotalGross->minorUnits(),
				$line->lineDiscount->minorUnits(),
				$line->amount->net()->minorUnits(),
				$line->amount->tax()->minorUnits(),
				$line->amount->gross()->minorUnits(),
				$line->lineTotal->minorUnits(),
				$order->currency()->code(),
				$order->baseCurrency()->code(),
				$line->baseAmount->net()->minorUnits(),
				$line->baseLineDiscount->minorUnits(),
				$line->baseAmount->tax()->minorUnits(),
				$line->baseAmount->gross()->minorUnits(),
				$line->taxClass ?? '',
				$line->isTaxable ? 1 : 0,
				$line->priceSource,
				$position,
			);
		}

		$this->statements->insertRows( self::INSERT_LINE, $rows );

		$ids = array();

		foreach ( $this->statements->rows( self::LINE_IDS, $orderId ) as $row ) {
			$ids[ (string) $row['line_uuid'] ] = (int) $row['id'];
		}

		return array_map(
			static function ( string $uuid ) use ( $ids ): int {
				if ( ! isset( $ids[ $uuid ] ) ) {
					throw new \LogicException( sprintf( 'The line %s was written but not read back.', $uuid ) );
				}

				return $ids[ $uuid ];
			},
			$uuids
		);
	}

	/**
	 * Inserts every option of every line in one statement; sends nothing when there is none.
	 *
	 * @since 0.1.0
	 *
	 * @param NewOrder           $order   The document.
	 * @param array<string, int> $lineIds Each line's id, by its key.
	 */
	public function insertLineOptions( NewOrder $order, array $lineIds ): void {
		$this->statements->requireTransaction( __METHOD__ );

		$rows = array();

		foreach ( $order->lines as $line ) {
			foreach ( $line->options as $position => $option ) {
				$rows[] = array( $lineIds[ $line->key ], $option->axisKey, $option->axisLabel, $option->valueKey, $option->valueLabel, $order->locale->toString(), $position );
			}
		}

		if ( array() !== $rows ) {
			$this->statements->insertRows( self::INSERT_LINE_OPTION, $rows );
		}
	}

	/**
	 * Inserts the order's adjustments in one statement, then reads their ids back; sends nothing when there is none.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException When the adjustments read back are not those written.
	 *
	 * @param int                $orderId The order.
	 * @param NewOrder           $order   The document.
	 * @param array<string, int> $lineIds Each line's id, by its key.
	 * @return list<int> Each adjustment's id, by its position.
	 */
	public function insertAdjustments( int $orderId, NewOrder $order, array $lineIds ): array {
		$this->statements->requireTransaction( __METHOD__ );

		if ( array() === $order->adjustments ) {
			return array();
		}

		$rows = array();

		foreach ( $order->adjustments as $position => $adjustment ) {
			$rows[] = array(
				$orderId,
				null === $adjustment->lineKey ? 0 : $lineIds[ $adjustment->lineKey ],
				$adjustment->scope,
				$adjustment->type,
				$adjustment->source,
				$adjustment->label,
				$order->locale->toString(),
				$adjustment->authoredAmountBasis->value,
				...self::minorUnits( $adjustment->amount, $adjustment->taxed->net(), $adjustment->taxed->tax(), $adjustment->taxed->gross() ),
				...array( $order->currency()->code(), $order->baseCurrency()->code() ),
				...self::minorUnits( $adjustment->baseAmount, $adjustment->baseTaxed->net(), $adjustment->baseTaxed->tax(), $adjustment->baseTaxed->gross() ),
				...array( $adjustment->calculationBase ?? '', $adjustment->taxClass ?? '', $adjustment->isTaxable ? 1 : 0, $position ),
			);
		}

		$this->statements->insertRows( self::INSERT_ADJUSTMENT, $rows );

		$ids = array();

		foreach ( $this->statements->rows( self::ADJUSTMENT_IDS, $orderId ) as $row ) {
			$ids[] = (int) $row['id'];
		}

		if ( count( $ids ) !== count( $rows ) ) {
			throw new \LogicException( sprintf( '%d adjustments were written and %d read back.', count( $rows ), count( $ids ) ) );
		}

		return $ids;
	}

	/**
	 * Inserts every tax component of every line and adjustment in one statement; sends nothing when there is none.
	 *
	 * @since 0.1.0
	 *
	 * @param int                $orderId       The order.
	 * @param NewOrder           $order         The document.
	 * @param array<string, int> $lineIds       Each line's id, by its key.
	 * @param int[]              $adjustmentIds Each adjustment's id, by its position.
	 * @param int                $totalsVersion The totals version the components belong to.
	 *
	 * @phpstan-param list<int> $adjustmentIds
	 */
	public function insertTaxComponents( int $orderId, NewOrder $order, array $lineIds, array $adjustmentIds, int $totalsVersion ): void {
		$this->statements->requireTransaction( __METHOD__ );

		$rows = array();

		foreach ( $order->lines as $line ) {
			foreach ( $line->taxComponents as $component ) {
				$rows[] = $this->componentRow( $orderId, $lineIds[ $line->key ], 0, self::LINE_SCOPE, $component, $order->currency(), $totalsVersion );
			}
		}

		foreach ( $order->adjustments as $position => $adjustment ) {
			foreach ( $adjustment->taxComponents as $component ) {
				$rows[] = $this->componentRow( $orderId, 0, $adjustmentIds[ $position ], self::ADJUSTMENT_SCOPE, $component, $order->currency(), $totalsVersion );
			}
		}

		if ( array() !== $rows ) {
			$this->statements->insertRows( self::INSERT_TAX_COMPONENT, $rows );
		}
	}

	/**
	 * Inserts the billing address, and the shipping address when there is one, in one statement.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $orderId The order.
	 * @param NewOrder $order   The document.
	 */
	public function insertAddresses( int $orderId, NewOrder $order ): void {
		$this->statements->requireTransaction( __METHOD__ );

		$rows = array( self::addressRow( $orderId, self::BILLING, $order->billingAddress ) );

		if ( null !== $order->shippingAddress ) {
			$rows[] = self::addressRow( $orderId, self::SHIPPING, $order->shippingAddress );
		}

		$this->statements->insertRows( self::INSERT_ADDRESS, $rows );
	}

	/**
	 * Inserts the order's checkout field values in one statement, each with its position among them and the locale its labels were resolved in; sends nothing when there is none.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $orderId The order.
	 * @param NewOrder $order   The document.
	 */
	public function insertFieldValues( int $orderId, NewOrder $order ): void {
		$this->statements->requireTransaction( __METHOD__ );

		$rows = array();

		foreach ( $order->fieldValues as $position => $value ) {
			$rows[] = array( $orderId, $value->key, $value->source, $value->section, $value->type, $value->label, $value->value, (string) $value->valueLabel, $value->locale, $position );
		}

		if ( array() !== $rows ) {
			$this->statements->insertRows( self::INSERT_FIELD_VALUE, $rows );
		}
	}

	/**
	 * Inserts a totals snapshot as the order's current one.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException When the trace cannot be written as JSON.
	 *
	 * @param int      $orderId             The order.
	 * @param NewOrder $order               The document.
	 * @param int      $conversionContextId The frozen rate the snapshot was calculated at.
	 * @param int      $version             The snapshot's version.
	 * @return int The snapshot's id.
	 */
	public function insertTotals( int $orderId, NewOrder $order, int $conversionContextId, int $version ): int {
		$this->statements->requireTransaction( __METHOD__ );

		$totals = $order->totals;
		$trace  = wp_json_encode( $totals->trace );

		if ( false === $trace ) {
			throw new \LogicException( 'The calculation trace cannot be written as JSON.' );
		}

		$this->statements->execute(
			self::INSERT_TOTALS,
			$orderId,
			$version,
			$order->currency()->code(),
			$order->baseCurrency()->code(),
			$conversionContextId,
			...self::minorUnits( $totals->subtotal, $totals->discountTotal, $totals->shippingTotal, $totals->feeTotal, $totals->taxTotal, $totals->grandTotal ),
			...self::minorUnits( $totals->subtotalGross, $totals->discountTotalGross, $totals->shippingTotalGross, $totals->feeTotalGross ),
			...self::minorUnits( ...$totals->baseAmounts() ),
			...array(
				$totals->taxRoundingMode,
				$totals->priceEntryMode,
				$totals->crossZonePolicy,
				$totals->taxDisplayMode ?? '',
				$order->marketId ?? 0,
				$order->locale->toString(),
				$totals->rateVersion ?? 0,
				$trace,
			)
		);

		return $this->statements->lastInsertId();
	}

	/**
	 * Points the order at the totals snapshot its totals were copied from.
	 *
	 * @since 0.1.0
	 *
	 * @param int $orderId  The order.
	 * @param int $totalsId The snapshot.
	 * @return bool True when the order was found.
	 */
	public function setCurrentTotals( int $orderId, int $totalsId ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === $this->statements->execute( self::SET_CURRENT_TOTALS, $totalsId, $orderId );
	}

	/**
	 * Appends an order event.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $orderId       The order.
	 * @param Machine  $machine       Which status changed.
	 * @param string   $from          The status before; empty for the order's first event.
	 * @param string   $to            The status after.
	 * @param string   $reason        Why.
	 * @param string   $actorType     `user` or `system`.
	 * @param int|null $actorId       The user on whose authority, or null.
	 * @param string   $correlationId The request's correlation id.
	 * @return int The event row's id.
	 */
	public function appendEvent( int $orderId, Machine $machine, string $from, string $to, string $reason, string $actorType, ?int $actorId, string $correlationId ): int {
		$this->statements->requireTransaction( __METHOD__ );

		$this->statements->execute( self::APPEND_EVENT, $orderId, $machine->value, $from, $to, $reason, $actorType, $actorId ?? 0, $correlationId );

		return $this->statements->lastInsertId();
	}

	/**
	 * Appends an event of one of the order's machines that changes no status, naming what it records.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Outside a transaction, or when no order has the id.
	 *
	 * @param int      $orderId       The order.
	 * @param Machine  $machine       The machine the event is of, whose status it copies.
	 * @param string   $reason        What happened.
	 * @param string   $reference     The uuid of what it records.
	 * @param string   $actorType     `user` or `system`.
	 * @param int|null $actorId       The user on whose authority, or null.
	 * @param string   $correlationId The request's correlation id.
	 * @return int The event row's id.
	 */
	public function appendAudit( int $orderId, Machine $machine, string $reason, string $reference, string $actorType, ?int $actorId, string $correlationId ): int {
		$this->statements->requireTransaction( __METHOD__ );

		if ( 1 !== $this->statements->execute( self::APPEND_AUDIT, $machine->value, $machine->statusColumn(), $machine->statusColumn(), $reason, $reference, $actorType, $actorId ?? 0, $correlationId, $orderId ) ) {
			throw new \LogicException( sprintf( 'Order %d has no row to record an event of: the caller\'s lock rules that out.', $orderId ) );
		}

		return $this->statements->lastInsertId();
	}

	/**
	 * Reads the order with a locking read.
	 *
	 * @since 0.1.0
	 *
	 * @param int $orderId The order's internal id.
	 * @return LockedOrder|null The order, or null when there is none.
	 */
	public function lock( int $orderId ): ?LockedOrder {
		$this->statements->requireTransaction( __METHOD__ );

		$row = $this->statements->rows( self::LOCK, $orderId )[0] ?? null;

		if ( null === $row ) {
			return null;
		}

		$money = self::money( Currency::of( (string) $row['currency'] ) );
		$base  = self::money( Currency::of( (string) $row['base_currency'] ) );

		return new LockedOrder(
			(int) $row['id'],
			(string) $row['uuid'],
			(string) $row['order_number'],
			OrderChannel::from( (string) $row['channel'] ),
			OrderStatus::from( (string) $row['status'] ),
			PaymentStatus::from( (string) $row['payment_status'] ),
			$money( $row['grand_total_minor'] ),
			$money( $row['authorized_minor'] ),
			$money( $row['paid_minor'] ),
			$money( $row['refunded_minor'] ),
			$money( $row['due_minor'] ),
			$base( $row['base_grand_total_minor'] ),
			$base( $row['base_authorized_minor'] ),
			$base( $row['base_paid_minor'] ),
			$base( $row['base_refunded_minor'] ),
			self::nullableId( $row['customer_id'] ),
			(string) $row['actor_type'],
			self::nullableId( $row['actor_id'] ),
			null === $row['hold_group'] ? null : (string) $row['hold_group'],
			null === $row['money_reconciled_at'] ? null : (string) $row['money_reconciled_at']
		);
	}

	/**
	 * Changes the order's status, when the registry allows it from the status the order is in.
	 *
	 * @since 0.1.0
	 *
	 * @param int           $orderId                The order.
	 * @param OrderStatus   $to                     The status entered.
	 * @param OrderStatus[] $allowedFrom            The statuses it may be entered from.
	 * @param bool          $requiresSettledPayment Whether the order's payment status must be settled.
	 * @return bool True when the order changed.
	 *
	 * @phpstan-param list<OrderStatus> $allowedFrom
	 */
	public function transition( int $orderId, OrderStatus $to, array $allowedFrom, bool $requiresSettledPayment ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === $this->statements->execute(
			self::TRANSITION,
			$to->value,
			$orderId,
			array_map( static fn( OrderStatus $status ): string => $status->value, $allowedFrom ),
			$requiresSettledPayment ? 1 : 0,
			array_map( static fn( PaymentStatus $status ): string => $status->value, PaymentStatus::settled() )
		);
	}

	/**
	 * Adds a payment's amounts to the order's payment projection, and writes its payment status.
	 *
	 * @since 0.1.0
	 *
	 * @param int           $orderId The order.
	 * @param PaymentDelta  $delta   What the payment adds.
	 * @param PaymentStatus $status  The payment status once the amounts are added.
	 * @return bool True when the order changed; false when a condition did not hold.
	 */
	public function recordPayment( int $orderId, PaymentDelta $delta, PaymentStatus $status ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		list( $authorized, $captured, $refunded, $baseAuthorized, $baseCaptured, $baseRefunded ) = self::minorUnits( $delta->authorized, $delta->captured, $delta->refunded, $delta->baseAuthorized, $delta->baseCaptured, $delta->baseRefunded );

		return 1 === $this->statements->execute(
			self::RECORD_PAYMENT,
			// SET: the amount due, the three amounts, their base twins and the payment status.
			$captured,
			$refunded,
			$authorized,
			$captured,
			$refunded,
			$baseAuthorized,
			$baseCaptured,
			$baseRefunded,
			$status->value,
			// WHERE: the order and its currencies, then the caps.
			$orderId,
			$delta->currency()->code(),
			$delta->baseCurrency()->code(),
			$authorized,
			$captured,
			$refunded,
			$captured,
			$baseAuthorized,
			$baseCaptured,
			$baseRefunded,
			$baseCaptured,
			$captured,
			$refunded
		);
	}

	/**
	 * Flags the order as holding money a person must reconcile.
	 *
	 * @since 0.1.0
	 *
	 * @param int $orderId The order.
	 * @return bool True when the order was found.
	 */
	public function markUnreconciled( int $orderId ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === $this->statements->execute( self::MARK_UNRECONCILED, $orderId );
	}

	/**
	 * Locks an order's row by its public identifier, inside the caller's transaction, and reads whether it holds money a person must reconcile.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Outside a transaction.
	 *
	 * @param string $orderUuid The order's public identifier.
	 * @return array{id: int, has_unreconciled_money: bool}|null The order's id and its flag; null when there is no such order.
	 */
	public function lockReconciliation( string $orderUuid ): ?array {
		$this->statements->requireTransaction( __METHOD__ );

		$row = self::isUuid( $orderUuid ) ? ( $this->statements->rows( self::LOCK_RECONCILIATION, $orderUuid )[0] ?? null ) : null;

		return null === $row ? null : array(
			'id'                     => (int) $row['id'],
			'has_unreconciled_money' => 1 === (int) $row['has_unreconciled_money'],
		);
	}

	/**
	 * Lowers the flag of an order holding money a person must reconcile, inside the caller's transaction, only while it is raised, keeping when and why.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Outside a transaction.
	 *
	 * @param string      $orderUuid   The order's public identifier.
	 * @param string      $note        Why the person says the money is reconciled.
	 * @param string|null $newestMoney When the newest of the order's payment results that moved no money was recorded; null when it has none.
	 * @return bool True when the flag was lowered here; false when the order is not flagged, or there is none.
	 */
	public function clearUnreconciled( string $orderUuid, string $note, ?string $newestMoney ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		$after = $newestMoney ?? self::NO_MONEY;

		return self::isUuid( $orderUuid ) && 1 === $this->statements->execute( self::CLEAR_UNRECONCILED, $after, $note, $after, $orderUuid );
	}

	/**
	 * Reads whether an order holds money a person must reconcile, and when a person last cleared it, by its public identifier.
	 *
	 * @since 0.2.0
	 *
	 * @param string $orderUuid The order's public identifier.
	 * @return array{id: int, has_unreconciled_money: bool, money_reconciled_at: string|null}|null The order's id, its flag, and the
	 *         clearance, UTC to the microsecond, as the database clock wrote it, or null for never; null when there is no such order.
	 */
	public function reconciliation( string $orderUuid ): ?array {
		$row = self::isUuid( $orderUuid ) ? ( $this->statements->rows( self::RECONCILIATION, $orderUuid )[0] ?? null ) : null;

		return null === $row ? null : array(
			'id'                     => (int) $row['id'],
			'has_unreconciled_money' => 1 === (int) $row['has_unreconciled_money'],
			'money_reconciled_at'    => null === $row['money_reconciled_at'] ? null : (string) $row['money_reconciled_at'],
		);
	}

	/**
	 * Reads a page of orders' payment amounts, in id order.
	 *
	 * @since 0.1.0
	 *
	 * @param int $afterId The last id of the page before, or 0 for the first page.
	 * @param int $limit   The most orders to read.
	 * @return list<array{id: int, uuid: string, grand_total: int, age_seconds: int, authorized: int, paid: int, refunded: int, base_authorized: int, base_paid: int, base_refunded: int}> The orders, in minor
	 *         units, each with its grand total and how long ago it was placed.
	 */
	public function paymentAmounts( int $afterId, int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'              => (int) $row['id'],
				'uuid'            => (string) $row['uuid'],
				'grand_total'     => (int) $row['grand_total_minor'],
				'age_seconds'     => (int) $row['age_seconds'],
				'authorized'      => (int) $row['authorized_minor'],
				'paid'            => (int) $row['paid_minor'],
				'refunded'        => (int) $row['refunded_minor'],
				'base_authorized' => (int) $row['base_authorized_minor'],
				'base_paid'       => (int) $row['base_paid_minor'],
				'base_refunded'   => (int) $row['base_refunded_minor'],
			),
			$this->statements->rows( self::PAYMENT_AMOUNTS, $afterId, $limit )
		);
	}

	/**
	 * Reads the first orders flagged as holding money a person must reconcile, in id order.
	 *
	 * @since 0.1.0
	 *
	 * @param int $limit The most orders to read.
	 * @return list<array{id: int, uuid: string}> The orders.
	 */
	public function unreconciled( int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'   => (int) $row['id'],
				'uuid' => (string) $row['uuid'],
			),
			$this->statements->rows( self::UNRECONCILED, $limit )
		);
	}

	/**
	 * Reads the first orders whose current totals snapshot is not the one they point at, in id order.
	 *
	 * @since 0.1.0
	 *
	 * @param int $limit The most orders to read.
	 * @return list<array{id: int, uuid: string, points_at: int|null, current: int|null}> The orders, with the snapshot each points at and the one marked current.
	 */
	public function currentTotalsDrift( int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'        => (int) $row['id'],
				'uuid'      => (string) $row['uuid'],
				'points_at' => self::nullableId( $row['current_totals_id'] ),
				'current'   => self::nullableId( $row['current_id'] ),
			),
			$this->statements->rows( self::CURRENT_TOTALS_DRIFT, $limit )
		);
	}

	/**
	 * Reads an order for showing it: four reads, whatever the number of lines.
	 *
	 * The rows it is printed with, and each line's figure among them, are built from what the reads
	 * return (display()).
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The rows it is printed with.
	 *
	 * @param string $uuid The public identifier.
	 * @return OrderView|null The order, or null when there is none; a string that is not a UUID names none.
	 */
	public function findByUuid( string $uuid ): ?OrderView {
		$row = self::isUuid( $uuid ) ? ( $this->statements->rows( self::FIND_ORDER, $uuid )[0] ?? null ) : null;

		if ( null === $row ) {
			return null;
		}

		$orderId   = (int) $row['id'];
		$money     = self::money( Currency::of( (string) $row['currency'] ) );
		$addresses = array();

		foreach ( $this->statements->rows( self::FIND_ADDRESSES, $orderId ) as $address ) {
			$addresses[ (string) $address['role'] ] = self::address( $address );
		}

		$options = $this->lineOptions( $orderId );
		$lines   = $this->statements->rows( self::FIND_LINES, $orderId );
		$display = self::display( $row, $lines, $money );

		return new OrderView(
			(string) $row['uuid'],
			(string) $row['order_number'],
			OrderStatus::from( (string) $row['status'] ),
			PaymentStatus::from( (string) $row['payment_status'] ),
			FulfillmentStatus::from( (string) $row['fulfillment_status'] ),
			OrderChannel::from( (string) $row['channel'] ),
			Currency::of( (string) $row['currency'] ),
			Locale::of( (string) $row['locale'] ),
			(string) $row['email'],
			self::nullableId( $row['customer_id'] ),
			$money( $row['subtotal_minor'] ),
			$money( $row['discount_total_minor'] ),
			$money( $row['shipping_total_minor'] ),
			$money( $row['fee_total_minor'] ),
			$money( $row['tax_total_minor'] ),
			$money( $row['grand_total_minor'] ),
			$money( $row['paid_minor'] ),
			$money( $row['refunded_minor'] ),
			$money( $row['due_minor'] ),
			new \DateTimeImmutable( (string) $row['placed_at'], new \DateTimeZone( 'UTC' ) ),
			self::lineViews( $lines, $options, $money, $display['lines'] ),
			$addresses[ self::BILLING ],
			$addresses[ self::SHIPPING ] ?? null,
			$display['totals'],
			null === $row['transfer_lead_days'] ? null : (int) $row['transfer_lead_days']
		);
	}

	/**
	 * Reads what an order's access check needs, by its public identifier.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The public identifier.
	 * @return OrderAccess|null The facts, or null when there is no such order; a string that is not a UUID names none.
	 */
	public function findForAccess( string $uuid ): ?OrderAccess {
		$row = self::isUuid( $uuid ) ? ( $this->statements->rows( self::FIND_FOR_ACCESS, $uuid )[0] ?? null ) : null;

		return null === $row ? null : self::access( (string) $row['uuid'], $row );
	}

	/**
	 * Reads what a claim of a guest's order judges, by its public identifier.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The public identifier.
	 * @return ClaimableOrder|null The facts, or null when there is no such order; a string that is not a UUID names none.
	 */
	public function findForClaim( string $uuid ): ?ClaimableOrder {
		$row = self::isUuid( $uuid ) ? ( $this->statements->rows( self::FIND_FOR_CLAIM, $uuid )[0] ?? null ) : null;

		if ( null === $row ) {
			return null;
		}

		return new ClaimableOrder( (int) $row['id'], self::nullableId( $row['actor_id'] ), (string) $row['email'], self::access( $uuid, $row ) );
	}

	/**
	 * Makes an order a customer's while it still has no customer, inside the caller's transaction.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Outside a transaction.
	 *
	 * @param int $orderId    The order's internal id.
	 * @param int $customerId The customer record it becomes.
	 * @return bool True when the order changed; false when it has a customer already.
	 */
	public function claim( int $orderId, int $customerId ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		return 1 === $this->statements->execute( self::CLAIM, $customerId, $orderId );
	}

	/**
	 * Builds an order's access facts from a read that selected its customer, its key's hash and whether the key has expired.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $uuid The order's public identifier.
	 * @param array<string, mixed> $row  The row.
	 * @return OrderAccess The facts.
	 */
	private static function access( string $uuid, array $row ): OrderAccess {
		return new OrderAccess(
			$uuid,
			self::nullableId( $row['customer_id'] ),
			null === $row['access_key_hash'] ? null : (string) $row['access_key_hash'],
			'1' === (string) $row['key_expired']
		);
	}

	/**
	 * Reads a page of a customer's orders, newest first, leaving out the declined attempts.
	 *
	 * @since 0.2.0
	 *
	 * @param int $customerId The customer record.
	 * @param int $offset     How many of the customer's orders come before the page.
	 * @param int $limit      The most orders to read.
	 * @return list<OrderSummary> The orders.
	 */
	public function ownOrders( int $customerId, int $offset, int $limit ): array {
		return array_map(
			static fn( array $row ): OrderSummary => new OrderSummary(
				(string) $row['uuid'],
				(string) $row['order_number'],
				new \DateTimeImmutable( (string) $row['placed_at'], new \DateTimeZone( 'UTC' ) ),
				OrderStatus::from( (string) $row['status'] ),
				PaymentStatus::from( (string) $row['payment_status'] ),
				FulfillmentStatus::from( (string) $row['fulfillment_status'] ),
				Money::of( (int) $row['grand_total_minor'], Currency::of( (string) $row['currency'] ) )
			),
			$this->statements->rows( self::OWN_ORDERS, $customerId, OrderStatus::Failed->value, $offset, $limit )
		);
	}

	/**
	 * Reads what a refund of an order allocates its shares from: four reads, three without the shipping, whatever the number of lines.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $orderUuid    The order's public identifier.
	 * @param string[] $lineUuids    The public identifiers of the lines asked for.
	 * @param bool     $withShipping Whether the shipping is asked for.
	 * @return RefundableOrder|null The order, or null when there is none; a string that is not a UUID names none.
	 *
	 * @phpstan-param list<string> $lineUuids
	 */
	public function findRefundable( string $orderUuid, array $lineUuids, bool $withShipping ): ?RefundableOrder {
		$row = self::isUuid( $orderUuid ) ? ( $this->statements->rows( self::FIND_REFUNDABLE_ORDER, $orderUuid )[0] ?? null ) : null;

		if ( null === $row ) {
			return null;
		}

		$orderId  = (int) $row['id'];
		$version  = (int) $row['totals_version'];
		$currency = Currency::of( (string) $row['currency'] );
		$base     = Currency::of( (string) $row['base_currency'] );
		$lines    = array();

		foreach ( array() === $lineUuids ? array() : $this->statements->rows( self::FIND_REFUNDABLE_LINES, $orderId, $lineUuids ) as $line ) {
			$lines[ (string) $line['line_uuid'] ] = new RefundableLine(
				(int) $line['id'],
				(string) $line['line_uuid'],
				(int) $line['quantity'],
				(int) $line['refunded_quantity'],
				self::stored( AmountBasis::from( (string) $line['unit_amount_basis'] ), $line, 'line_', $currency, $base )
			);
		}

		$shipping = $withShipping ? ( $this->statements->rows( self::SHIPPING_TOTALS, $orderId, self::SHIPPING_ADJUSTMENTS )[0] ?? null ) : null;
		$shipped  = null !== $shipping && (int) $shipping['adjustments'] > 0;
		$scope    = $shipped ? self::SHIPPING_ADJUSTMENTS : '';
		$lineIds  = array_values( array_map( static fn( RefundableLine $line ): int => $line->id, $lines ) );

		return new RefundableOrder(
			$orderId,
			(string) $row['uuid'],
			$currency,
			$base,
			(int) $row['conversion_context_id'],
			$version,
			$lines,
			$shipped ? self::taxed( $shipping, '', $currency ) : null,
			$shipped ? self::taxed( $shipping, 'base_', $base ) : null,
			array() === $lineIds && ! $shipped ? array() : $this->refundableComponents( $orderId, $version, $lineIds, $scope, $currency, $base ),
			null === $row['money_reconciled_at'] ? null : (string) $row['money_reconciled_at']
		);
	}

	/**
	 * Adds a refund's units to its lines' refunded quantities, in one conditional update.
	 *
	 * @since 0.1.0
	 *
	 * @param int             $orderId The order the lines belong to.
	 * @param RefundedUnits[] $units   The units returned, one entry per line; at least one.
	 * @return bool True when every line moved.
	 *
	 * @phpstan-param non-empty-list<RefundedUnits> $units
	 */
	public function addRefundedQuantities( int $orderId, array $units ): bool {
		$this->statements->requireTransaction( __METHOD__ );

		$rows = array_map( static fn( RefundedUnits $line ): array => array( $line->lineId, $line->quantity, $line->refundedBefore ), $units );

		return count( $units ) === $this->statements->executeForRows( self::ADD_REFUNDED_QUANTITIES, $rows, $orderId );
	}

	/**
	 * Reads a page of order lines' refunded quantities, in id order.
	 *
	 * @since 0.1.0
	 *
	 * @param int $afterId The last id of the page before, or 0 for the first page.
	 * @param int $limit   The most lines to read.
	 * @return list<array{id: int, uuid: string, refunded: int}> The lines, each with its public identifier.
	 */
	public function refundedQuantities( int $afterId, int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'uuid'     => (string) $row['line_uuid'],
				'refunded' => (int) $row['refunded_quantity'],
			),
			$this->statements->rows( self::REFUNDED_QUANTITIES, $afterId, $limit )
		);
	}

	/**
	 * Reads the tax components of some lines, and of the shipping when its scope is given, at one totals version.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $orderId  The order.
	 * @param int      $version  Its current totals version.
	 * @param int[]    $lineIds  The lines.
	 * @param string   $scope    The shipping adjustments' scope, or '' for no shipping.
	 * @param Currency $currency The order's currency.
	 * @param Currency $base     The base currency.
	 * @return list<StoredTaxComponent> The components, in id order.
	 *
	 * @phpstan-param list<int> $lineIds
	 */
	private function refundableComponents( int $orderId, int $version, array $lineIds, string $scope, Currency $currency, Currency $base ): array {
		return array_map(
			static fn( array $row ): StoredTaxComponent => new StoredTaxComponent(
				(int) $row['id'],
				self::nullableId( $row['order_line_id'] ),
				self::stored( AmountBasis::from( (string) $row['authored_amount_basis'] ), $row, '', $currency, $base )
			),
			$this->statements->rows( self::FIND_REFUNDABLE_COMPONENTS, $orderId, $version, $lineIds, $scope )
		);
	}

	/**
	 * Builds a stored amount from a row's net, tax and gross columns and their base twins.
	 *
	 * @since 0.1.0
	 *
	 * @param AmountBasis          $basis    The basis it was authored in.
	 * @param array<string, mixed> $row      The row.
	 * @param string               $prefix   What the columns' names begin with after `base_`, such as `line_`.
	 * @param Currency             $currency The order's currency.
	 * @param Currency             $base     The base currency.
	 * @return StoredAmount The amount.
	 */
	private static function stored( AmountBasis $basis, array $row, string $prefix, Currency $currency, Currency $base ): StoredAmount {
		return new StoredAmount( $basis, self::taxed( $row, $prefix, $currency ), self::taxed( $row, 'base_' . $prefix, $base ) );
	}

	/**
	 * Builds net, tax and gross from a row's three columns of one prefix.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $row      The row.
	 * @param string               $prefix   What the columns' names begin with, such as `base_line_`.
	 * @param Currency             $currency Their currency.
	 * @return TaxedMoney The figures.
	 */
	private static function taxed( array $row, string $prefix, Currency $currency ): TaxedMoney {
		$money = self::money( $currency );

		return new TaxedMoney( $money( $row[ $prefix . 'net_minor' ] ), $money( $row[ $prefix . 'tax_minor' ] ), $money( $row[ $prefix . 'gross_minor' ] ) );
	}

	/**
	 * Reads what each of an order's lines sells, by variant, with the order's market and fulfilment location.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Answers the order's market and fulfilment location too.
	 *
	 * @param int $orderId The order.
	 * @return OrderStockLines The lines, by variant and then by id, and the order's facts; none for no such order.
	 */
	public function stockLines( int $orderId ): OrderStockLines {
		$rows = $this->statements->rows( self::STOCK_LINES, $orderId );

		if ( array() === $rows ) {
			return OrderStockLines::none();
		}

		return new OrderStockLines(
			array_map(
				static fn( array $row ): array => array(
					'orderLineId' => (int) $row['id'],
					'variantId'   => (int) $row['variant_id'],
					'quantity'    => (int) $row['quantity'],
				),
				$rows
			),
			null === $rows[0]['market_id'] ? null : (int) $rows[0]['market_id'],
			null === $rows[0]['fulfilment_location_id'] ? null : (int) $rows[0]['fulfilment_location_id']
		);
	}

	/**
	 * Tells whether any order is fulfilled from a location.
	 *
	 * @since 0.2.0
	 *
	 * @param int $locationId The location's id.
	 * @return bool True when one is.
	 */
	public function anyFulfilledFrom( int $locationId ): bool {
		return '1' === (string) ( $this->statements->rows( self::ORDERS_AT_LOCATION, $locationId )[0]['fulfilled'] ?? '0' );
	}

	/**
	 * Reads the location each of some orders is fulfilled from.
	 *
	 * @since 0.2.0
	 *
	 * @param int[] $orderIds The orders.
	 * @return array<int, int|null> Each order found, by id, with its location or null for none recorded.
	 *
	 * @phpstan-param list<int> $orderIds
	 */
	public function fulfilmentLocationsOf( array $orderIds ): array {
		$found = array();

		if ( array() === $orderIds ) {
			return $found;
		}

		foreach ( $this->statements->rows( self::FULFILMENT_LOCATIONS_OF, $orderIds ) as $row ) {
			$found[ (int) $row['id'] ] = null === $row['fulfilment_location_id'] ? null : (int) $row['fulfilment_location_id'];
		}

		return $found;
	}

	/**
	 * Reads an order's internal id by its public identifier.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The order's public identifier.
	 * @return int|null The id, or null when there is no such order.
	 */
	public function idOf( string $uuid ): ?int {
		$rows = $this->statements->rows( self::ORDER_ID, $uuid );

		return array() === $rows ? null : (int) $rows[0]['id'];
	}

	/**
	 * Reads the checkout field values of some orders, in one statement; sends nothing for no order.
	 *
	 * @since 0.2.0
	 *
	 * @param int[] $orderIds The orders.
	 * @return array<int, list<array{key: string, source: string, section: string, type: string, label: string, field_value: string|null, value_label: string|null, locale: string}>>
	 *         Each order that has values, by id, with its values in the order the form showed their fields.
	 *
	 * @phpstan-param list<int> $orderIds
	 */
	public function fieldValuesOf( array $orderIds ): array {
		$found = array();

		if ( array() === $orderIds ) {
			return $found;
		}

		foreach ( $this->statements->rows( self::FIELD_VALUES_OF, $orderIds ) as $row ) {
			$found[ (int) $row['order_id'] ][] = array(
				'key'         => (string) $row['field_key'],
				'source'      => (string) $row['field_source'],
				'section'     => (string) $row['section'],
				'type'        => (string) $row['type'],
				'label'       => (string) $row['label_snapshot'],
				'field_value' => null === $row['field_value'] ? null : (string) $row['field_value'],
				'value_label' => null === $row['value_label_snapshot'] ? null : (string) $row['value_label_snapshot'],
				'locale'      => (string) $row['locale_snapshot'],
			);
		}

		return $found;
	}

	/**
	 * Reads an order's public identifier, status and payment status, and its last clearance, without a lock.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Reads the payment status and the clearance too.
	 *
	 * @param int $orderId The order's internal id.
	 * @return array{uuid: string, status: OrderStatus, payment_status: PaymentStatus, money_reconciled_at: string|null, customer_id: int|null, actor_id: int|null}|null
	 *         The six: the clearance UTC to the microsecond or null for never, the customer record and the user who placed it
	 *         or null for none; null when there is no such order.
	 */
	public function statusOf( int $orderId ): ?array {
		$row = $this->statements->rows( self::STATUS_OF, $orderId )[0] ?? null;

		return null === $row ? null : array(
			'uuid'                => (string) $row['uuid'],
			'status'              => OrderStatus::from( (string) $row['status'] ),
			'payment_status'      => PaymentStatus::from( (string) $row['payment_status'] ),
			'money_reconciled_at' => null === $row['money_reconciled_at'] ? null : (string) $row['money_reconciled_at'],
			'customer_id'         => self::nullableId( $row['customer_id'] ),
			'actor_id'            => self::nullableId( $row['actor_id'] ),
		);
	}

	/**
	 * Reads a page of the orders still pending payment whose grand total is zero, placed at least a while ago, in id order.
	 *
	 * @since 0.1.0
	 *
	 * @param int $olderThanSeconds How long ago they were placed, at least, by the database's clock.
	 * @param int $afterId          The last id of the page before, or 0 for the first page.
	 * @param int $limit            The most orders to read.
	 * @return list<int> The orders' internal ids.
	 */
	public function pendingNothingDue( int $olderThanSeconds, int $afterId, int $limit ): array {
		return array_map(
			static fn( array $row ): int => (int) $row['id'],
			$this->statements->rows( self::NOTHING_DUE_IN_STATUS, OrderStatus::PendingPayment->value, $olderThanSeconds, $afterId, $limit )
		);
	}

	/**
	 * Reads the options of an order's lines: one read.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order.
	 * @return array<int, list<LineOption>> Each line's options, in their order, by the line's id.
	 */
	private function lineOptions( int $orderId ): array {
		$options = array();

		foreach ( $this->statements->rows( self::FIND_LINE_OPTIONS, $orderId ) as $row ) {
			$options[ (int) $row['order_line_id'] ][] = new LineOption( (string) $row['axis_key_snapshot'], (string) $row['axis_label_snapshot'], (string) $row['value_key_snapshot'], (string) $row['value_label_snapshot'] );
		}

		return $options;
	}

	/**
	 * Builds an order's lines from their rows, with their options and the figure each is printed with.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Takes the rows, the options and each line's figure, which findByUuid() read and built.
	 *
	 * @param array    $rows     The lines' rows, as FIND_LINES reads them, in their order.
	 * @param array    $options  Each line's options, by the line's id.
	 * @param \Closure $money    Builds an amount in the order's currency from a column's value.
	 * @param Money[]  $displays Each line's figure among the order's rows, in the lines' order.
	 * @return list<OrderLineView> The lines, in their order.
	 *
	 * @phpstan-param list<array<string, mixed>>  $rows
	 * @phpstan-param array<int, list<LineOption>> $options
	 * @phpstan-param \Closure(mixed): Money      $money
	 * @phpstan-param list<Money>                 $displays
	 */
	private static function lineViews( array $rows, array $options, \Closure $money, array $displays ): array {
		return array_map(
			static fn( array $row, Money $display ): OrderLineView => new OrderLineView(
				(string) $row['line_uuid'],
				(string) $row['sku_snapshot'],
				(string) $row['title_snapshot'],
				(string) $row['variant_label_snapshot'],
				(int) $row['quantity'],
				AmountBasis::from( (string) $row['unit_amount_basis'] ),
				$money( $row['unit_price_minor'] ),
				$money( $row['line_subtotal_minor'] ),
				$money( $row['line_discount_minor'] ),
				self::lineAmount( $row, $money ),
				$money( $row['line_total_minor'] ),
				$options[ (int) $row['id'] ] ?? array(),
				$display
			),
			$rows,
			$displays
		);
	}

	/**
	 * Builds the rows an order is printed with, and each line's figure among them, from what its reads return, through the one function that decides them (OrderDisplay::of()).
	 *
	 * A figure an order placed before it was kept does not have is NULL in its column, and null
	 * here; so is the mode such an order did not record. Each line is handed over as its figures
	 * before its discounts and the net it keeps after them.
	 *
	 * @since 0.2.0
	 *
	 * @param array    $row   The order's row, as FIND_ORDER reads it.
	 * @param array    $lines Its lines' rows, as FIND_LINES reads them, in their order.
	 * @param \Closure $money Builds an amount in the order's currency from a column's value.
	 * @return array{totals: DisplayTotals, lines: list<Money>} The rows, and each line's figure among them.
	 *
	 * @phpstan-param array<string, mixed>       $row
	 * @phpstan-param list<array<string, mixed>> $lines
	 * @phpstan-param \Closure(mixed): Money     $money
	 */
	private static function display( array $row, array $lines, \Closure $money ): array {
		$kept = static fn( mixed $minor ): ?Money => null === $minor ? null : $money( $minor );

		return OrderDisplay::of(
			null === $row['tax_display_mode_snapshot'] ? null : (string) $row['tax_display_mode_snapshot'],
			array(
				'subtotal' => array( $money( $row['subtotal_minor'] ), $kept( $row['subtotal_gross_minor'] ) ),
				'discount' => array( $money( $row['discount_total_minor'] ), $kept( $row['discount_total_gross_minor'] ) ),
				'shipping' => array( $money( $row['shipping_total_minor'] ), $kept( $row['shipping_total_gross_minor'] ) ),
				'fees'     => array( $money( $row['fee_total_minor'] ), $kept( $row['fee_total_gross_minor'] ) ),
			),
			$money( $row['tax_total_minor'] ),
			$money( $row['grand_total_minor'] ),
			array_map( static fn( array $line ): array => array( $kept( $line['line_subtotal_net_minor'] ), $kept( $line['line_subtotal_gross_minor'] ), $money( $line['line_net_minor'] ) ), $lines )
		);
	}

	/**
	 * Builds a line's amount after its discounts from its row: net, tax and gross.
	 *
	 * @since 0.2.0
	 *
	 * @param array    $row   The line's row, as FIND_LINES reads it.
	 * @param \Closure $money Builds an amount in the order's currency from a column's value.
	 * @return TaxedMoney The amount.
	 *
	 * @phpstan-param array<string, mixed>   $row
	 * @phpstan-param \Closure(mixed): Money $money
	 */
	private static function lineAmount( array $row, \Closure $money ): TaxedMoney {
		return new TaxedMoney( $money( $row['line_net_minor'] ), $money( $row['line_tax_minor'] ), $money( $row['line_gross_minor'] ) );
	}

	/**
	 * Builds one tax component's row.
	 *
	 * @since 0.1.0
	 *
	 * @param int             $orderId       The order.
	 * @param int             $lineId        The line taxed, or 0.
	 * @param int             $adjustmentId  The adjustment taxed, or 0.
	 * @param string          $scope         LINE_SCOPE or ADJUSTMENT_SCOPE.
	 * @param NewTaxComponent $component     The component.
	 * @param Currency        $currency      The order's currency.
	 * @param int             $totalsVersion The totals version.
	 * @return list<mixed> The row's values, in INSERT_TAX_COMPONENT's order.
	 */
	private function componentRow( int $orderId, int $lineId, int $adjustmentId, string $scope, NewTaxComponent $component, Currency $currency, int $totalsVersion ): array {
		return array(
			$this->ids->generate(),
			$orderId,
			$lineId,
			$adjustmentId,
			$totalsVersion,
			$scope,
			$component->jurisdictionCode,
			$component->taxRateId ?? 0,
			$component->rateName,
			$component->rateMicropercent,
			$component->isCompound ? 1 : 0,
			$component->priority,
			$component->authoredAmountBasis->value,
			...self::minorUnits( $component->amount->net(), $component->amount->tax(), $component->amount->gross() ),
			...array( $currency->code() ),
			...self::minorUnits( $component->base->net(), $component->base->tax(), $component->base->gross() ),
			...array( $component->residualMinor ),
		);
	}

	/**
	 * Builds one address's row.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $orderId The order.
	 * @param string  $role    BILLING or SHIPPING.
	 * @param Address $address The address.
	 * @return list<mixed> The row's values, in INSERT_ADDRESS's order.
	 */
	private static function addressRow( int $orderId, string $role, Address $address ): array {
		return array( $orderId, $role, $address->firstName(), $address->lastName(), $address->company(), $address->line1(), $address->line2(), $address->city(), $address->region(), $address->postcode(), $address->country(), $address->phone(), $address->email(), $address->taxId() );
	}

	/**
	 * Builds an address from its row.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return Address The address.
	 */
	private static function address( array $row ): Address {
		return new Address(
			(string) $row['country'],
			first_name: (string) $row['first_name'],
			last_name: (string) $row['last_name'],
			company: (string) $row['company'],
			line1: (string) $row['line1'],
			line2: (string) $row['line2'],
			city: (string) $row['city'],
			region: (string) $row['region'],
			postcode: (string) $row['postcode'],
			phone: (string) $row['phone'],
			email: (string) $row['email'],
			tax_id: (string) $row['tax_id']
		);
	}

	/**
	 * Returns the minor units of amounts, in order.
	 *
	 * @since 0.1.0
	 *
	 * @param Money ...$amounts The amounts.
	 * @return list<int> Their minor units.
	 */
	private static function minorUnits( Money ...$amounts ): array {
		return array_map( static fn( Money $amount ): int => $amount->minorUnits(), array_values( $amounts ) );
	}

	/**
	 * Returns a builder of amounts in one currency from column values.
	 *
	 * @since 0.1.0
	 *
	 * @param Currency $currency The currency.
	 * @return \Closure(mixed): Money The builder.
	 */
	private static function money( Currency $currency ): \Closure {
		return static fn( mixed $minor ): Money => Money::of( (int) $minor, $currency );
	}

	/**
	 * Reads a nullable id column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value The column's value.
	 * @return int|null The id, or null.
	 */
	private static function nullableId( mixed $value ): ?int {
		return null === $value ? null : (int) $value;
	}

	/**
	 * Tells whether a string is a UUID in its canonical form.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The string.
	 * @return bool True when it is.
	 */
	private static function isUuid( string $uuid ): bool {
		return 1 === preg_match( self::UUID_PATTERN, $uuid );
	}
}
