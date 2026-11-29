<?php
/**
 * PaymentRepository: the statements of the payment tables, named by what they do
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Payment\Domain;

use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The payment module's port to its tables: intents, and the ledger of what gateways reported.
 *
 * Owns one fact: which statements the payment service may send. Every change of an intent's
 * state is one conditional update whose WHERE clause lists the states IntentTransitions allows
 * the target to be entered from, so a method that returns false was refused by the database.
 * The ledger is appended to and never changed; appending a result is also the claim that
 * applies it once, by its provider, provider object, operation and outcome.
 *
 * Every method that writes runs only inside the caller's transaction, and refuses to run
 * outside one.
 *
 * @since 0.1.0
 */
interface PaymentRepository {

	/**
	 * Inserts an intent in its first state, with its amounts frozen and the mode it is created in.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The mode was added.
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
	public function insertIntent( int $orderId, string $uuid, string $gatewayId, Mode $mode, Money $amount, Money $baseAmount, int $conversionContextId ): int;

	/**
	 * Reads an intent with a locking read: its latest committed row, locked until the caller commits.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return PaymentIntent|null The intent, or null when there is none.
	 */
	public function lock( string $uuid ): ?PaymentIntent;

	/**
	 * Reads an intent without locking it, to decide whether a gateway call is worth making.
	 *
	 * @since 0.1.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return PaymentIntent|null The intent, or null when there is none.
	 */
	public function find( string $uuid ): ?PaymentIntent;

	/**
	 * Reads when the newest ledger row of an intent that the projection refused was recorded: money a person must reconcile, unless a person cleared the order's unreconciled money since.
	 *
	 * @since 0.2.0
	 *
	 * @param int $intentId The intent.
	 * @return string|null The time, UTC to the microsecond, as the database clock wrote it; null when it has none.
	 */
	public function newestUnappliedOf( int $intentId ): ?string;

	/**
	 * Appends a gateway result to the ledger, which claims it: a result is applied once.
	 *
	 * @since 0.1.0
	 *
	 * @param PaymentIntent $intent        The intent the result is about, locked.
	 * @param GatewayResult $result        The result.
	 * @param Money         $baseAmount    The result's amount in the order's base currency, at its frozen rate; zero when it has none.
	 * @param bool          $applied       Whether the result moves the projection: false for one parked for a person.
	 * @param string        $actorType     `user` or `system`.
	 * @param int|null      $actorId       The user on whose authority, or null.
	 * @param string        $correlationId The request's correlation id.
	 * @param string|null   $datedAfter    Optional. A time the row is dated after, by a microsecond at least, whatever the
	 *                                     database clock reads: the order's last clearance, for a row parked for a person;
	 *                                     null for the clock alone. Default null.
	 * @return int|null The ledger row's id; null when a row with the same provider, provider object, operation and outcome exists.
	 */
	public function appendResult( PaymentIntent $intent, GatewayResult $result, Money $baseAmount, bool $applied, string $actorType, ?int $actorId, string $correlationId, ?string $datedAfter = null ): ?int;

	/**
	 * Reads the ledger row a result was first recorded in.
	 *
	 * @since 0.1.0
	 *
	 * @param GatewayResult $result The result.
	 * @return int|null The row's id, or null when the result has no row.
	 */
	public function findResult( GatewayResult $result ): ?int;

	/**
	 * Applies an approval to its intent: its state and the amount its operation moves.
	 *
	 * An authorization authorizes the amount and records the provider's reference; a capture
	 * captures it, never past what was authorized; a refund refunds it, never past what was
	 * captured, and leaves the intent refunded once everything captured is; a void cancels it,
	 * with why, and moves no amount.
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
	public function applyApproval( PaymentIntent $intent, GatewayResult $result, Money $baseAmount, ?VoidReason $voidReason = null ): bool;

	/**
	 * Fails an intent the gateway declined.
	 *
	 * @since 0.1.0
	 *
	 * @param int $intentId The intent.
	 * @return bool True when the intent changed; false when its state refused it.
	 */
	public function applyDecline( int $intentId ): bool;

	/**
	 * Reads one intent as reconciliation sees it, without a lock: its gateway and mode, its age, and when its wait runs out and whether it had, by the database's clock.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The intent's public identifier.
	 * @return IntentRef|null The intent, or null when there is none.
	 */
	public function ref( string $uuid ): ?IntentRef;

	/**
	 * Reads one intent by its gateway's own reference to it, without a lock, as ref() reads one by its uuid.
	 *
	 * @since 0.2.0
	 *
	 * @param string $gatewayId        The gateway.
	 * @param string $providerIntentId The gateway's reference to the intent.
	 * @return IntentRef|null The intent, or null when no intent of the gateway has the reference.
	 */
	public function findByProvider( string $gatewayId, string $providerIntentId ): ?IntentRef;

	/**
	 * Moves an intent to a state that waits: for the customer to act, or for the gateway to decide.
	 *
	 * @since 0.1.0
	 *
	 * @param int          $intentId         The intent.
	 * @param IntentStatus $to               IntentStatus::RequiresAction or IntentStatus::Processing.
	 * @param string|null  $providerIntentId The provider's reference to the intent, kept when one is already recorded.
	 * @param int          $actionSeconds    How long the wait may last, from the database's clock: for the customer to act, or for the gateway to decide.
	 * @return bool True when the intent changed; false when its state refused it.
	 */
	public function await( int $intentId, IntentStatus $to, ?string $providerIntentId, int $actionSeconds ): bool;

	/**
	 * Lists a page of the intents in some states that have not changed for a while, by the database's clock, in the order they were created.
	 *
	 * @since 0.1.0
	 *
	 * @param IntentStatus[] $states           The states.
	 * @param int            $olderThanSeconds How long they have not changed, at least.
	 * @param string         $afterUuid        The uuid of the last intent of the page before, or '' for the first page.
	 * @param int            $limit            The most to list.
	 * @return list<IntentRef> The intents, each with its gateway and mode, its age, and when its wait runs out and
	 *                         whether it had, by the database's clock.
	 *
	 * @phpstan-param list<IntentStatus> $states
	 */
	public function stale( array $states, int $olderThanSeconds, string $afterUuid, int $limit ): array;

	/**
	 * Counts the open intents (IntentStatus::open()) per gateway and mode, with one statement for every gateway.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array{gateway_id: string, mode: Mode, open: int, waiting: int, waited_seconds: int|null}> One row
	 *         per gateway and mode with open intents: how many are open, how many of them still wait for the
	 *         authorization's answer, and how long the one that has waited longest has gone unchanged, by the
	 *         database's clock; null when none waits.
	 */
	public function openIntents(): array;

	/**
	 * Records what a person stated of a payment received offline, beside the ledger row of its capture, in the transaction that appended the row.
	 *
	 * The intent, the order and who recorded it are the ledger row's own.
	 *
	 * @since 0.2.0
	 *
	 * @param int                    $transactionId The ledger row of the capture, appended in this transaction.
	 * @param OfflinePaymentEvidence $evidence      The day the money arrived, its reference and a note.
	 */
	public function insertOfflinePayment( int $transactionId, OfflinePaymentEvidence $evidence ): void;

	/**
	 * Counts a gateway's authorized intents created more than some days ago, by the database's clock: for an offline payment method, the orders still waiting for their money past the wait it allows.
	 *
	 * @since 0.2.0
	 *
	 * @param string $gatewayId The gateway.
	 * @param int    $days      How many days, at least 1.
	 * @return int How many.
	 */
	public function authorizedOlderThan( string $gatewayId, int $days ): int;

	/**
	 * Reads the gateway an order is paid through: its first intent's, by the intents' order key. One read, which locks nothing.
	 *
	 * For what an order's messages say of how it is paid.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order's internal id.
	 * @return string|null The gateway's id, or null for an order with no intent, which had nothing to pay.
	 */
	public function gatewayOf( int $orderId ): ?string;
}
