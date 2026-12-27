<?php

declare(strict_types=1);

namespace Kraite\Core\Trading\Exchange;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Kraite\Core\Exceptions\NonNotifiableException;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Order;
use Kraite\Core\Support\FreezeMode;
use Kraite\Core\Support\Math;
use Kraite\Core\Support\Proxies\ApiDataMapperProxy;
use Kraite\Core\Support\ValueObjects\ApiProperties;
use Kraite\Core\Support\ValueObjects\ApiResponse;

final class OrderExchangeOperations
{
    private ApiProperties $apiProperties;

    private Response $apiResponse;

    public function __construct(private readonly Order $order) {}

    public function apiAccount(): Account
    {
        return $this->order->position->account;
    }

    public function apiMapper(): ApiDataMapperProxy
    {
        return Exchange::forCanonical($this->apiAccount()->apiSystem->canonical)->mapper();
    }

    public function apiCancel(): ApiResponse
    {
        // Route to exchange-specific endpoints for stop/conditional orders
        if ($this->order->is_algo) {
            return match ($this->apiAccount()->apiSystem->canonical) {
                'binance' => $this->apiCancelAlgo(),
                'kucoin' => $this->apiCancelStopOrder(),
                'bitget' => $this->apiCancelPlanOrder(),
                default => $this->apiCancelDefault(), // Bybit uses same endpoint
            };
        }

        return $this->apiCancelDefault();
    }

    /**
     * Default cancel order implementation.
     */
    public function apiCancelDefault(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareOrderCancelProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->cancelOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveOrderCancelResponse($this->apiResponse)
        );
    }

    /**
     * Cancel an algo order via Binance's Algo Order API.
     */
    public function apiCancelAlgo(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareAlgoOrderCancelProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->cancelAlgoOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveAlgoOrderCancelResponse($this->apiResponse)
        );
    }

    /**
     * Modify an order's quantity and/or price on the exchange.
     *
     * Quantity and price flow as decimal strings end-to-end. Casting to
     * `?float` here would coerce any caller-provided string into a 64-bit
     * double, which PHP's default 14-digit float-to-string precision then
     * truncates before the mapper receives it — silent precision loss on
     * coarse-tick / low-price symbols and long-form qty values like
     * `58721234.123456789`. The mapper layer already does `(string) $value`
     * at the wire boundary, so accepting `string|int|float|null` here keeps
     * the value verbatim through to the request payload and aligns with
     * the engine's broader Math::* string-decimal discipline.
     *
     * @param  string|int|float|null  $quantity  Decimal quantity (preferred: string)
     * @param  string|int|float|null  $price  Decimal price (preferred: string)
     */
    public function apiModify(string|int|float|null $quantity = null, string|int|float|null $price = null): ApiResponse
    {
        if ($quantity === null || $quantity === '' || $quantity === 0 || $quantity === '0') {
            $quantity = $this->order->quantity;
        }

        if ($price === null || $price === '' || $price === 0 || $price === '0') {
            $price = $this->order->price;
        }

        $this->apiProperties = $this->apiMapper()->prepareOrderModifyProperties($this->order, $quantity, $price);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->modifyOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveOrderModifyResponse($this->apiResponse)
        );
    }

    /**
     * Query an order.
     */
    public function apiQuery(): ApiResponse
    {
        // Route to exchange-specific endpoints for stop/conditional orders
        if ($this->order->is_algo) {
            return match ($this->apiAccount()->apiSystem->canonical) {
                'binance' => $this->apiQueryAlgo(),
                'kucoin' => $this->apiQueryStopOrder(),
                'bitget' => $this->apiQueryPlanOrder(),
                default => $this->apiQueryDefault(), // Bybit uses same endpoint with orderFilter
            };
        }

        return $this->apiQueryDefault();
    }

    /**
     * Default order query implementation.
     */
    public function apiQueryDefault(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareOrderQueryProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->orderQuery($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveOrderQueryResponse($this->apiResponse)
        );
    }

    /**
     * Sync an order (query and update local record).
     */
    public function apiSync(): ApiResponse
    {
        // Route to exchange-specific sync for stop/conditional orders
        if ($this->order->is_algo) {
            return match ($this->apiAccount()->apiSystem->canonical) {
                'binance' => $this->apiSyncAlgo(),
                'kucoin' => $this->apiSyncStopOrder(),
                'bitget' => $this->apiSyncPlanOrder(),
                default => $this->apiSyncDefault(), // Bybit uses same endpoint
            };
        }

        return $this->apiSyncDefault();
    }

    /**
     * Default sync implementation.
     *
     * NOT_FOUND handling: Bybit and KuCoin return status = 'NOT_FOUND' when
     * an order is no longer in the active-orders list (typically because it
     * was filled or cancelled and the exchange moved it to history). Writing
     * that literal string to orders.status pollutes the DB — the observer
     * has no mapping for it and the order stays in limbo forever. Skip the
     * update and log instead; next sync will find a real status or a
     * history-aware sync method will pick it up.
     */
    public function apiSyncDefault(): ApiResponse
    {
        $apiResponse = $this->apiQueryDefault();

        if ($this->isUnknownToExchange($apiResponse)) {
            return $apiResponse;
        }

        $incomingQuantity = $apiResponse->result['quantity']
            ?? $apiResponse->result['original_quantity']
            ?? null;

        $this->order->recordFilledQuantity($apiResponse->result['executed_quantity'] ?? null);

        $this->updateSyncedAttributes([
            'status' => $apiResponse->result['status'],
            'quantity' => $this->resolveSyncedQuantity($incomingQuantity),
            'price' => $this->resolveSyncedPrice($apiResponse->result['price'] ?? null),
        ]);

        return $apiResponse;
    }

    /**
     * Place an order.
     */
    public function apiPlace(): ApiResponse
    {
        // Route to exchange-specific endpoints for stop/conditional orders
        if ($this->order->is_algo) {
            return match ($this->apiAccount()->apiSystem->canonical) {
                'binance' => $this->apiPlaceAlgo(),
                'kucoin' => $this->apiPlaceDefault(), // KuCoin uses same endpoint with stop params
                'bitget' => $this->apiPlaceTpslOrder(),
                default => $this->apiPlaceDefault(), // Bybit uses same endpoint with triggerPrice
            };
        }

        return $this->apiPlaceDefault();
    }

    /**
     * Default place order implementation.
     */
    public function apiPlaceDefault(): ApiResponse
    {
        $isBinance = $this->apiAccount()->apiSystem->canonical === 'binance';
        if ($isBinance && $this->order->opened_at !== null && $this->order->exchange_order_id === null) {
            return $this->reconcileBinancePlacement(false);
        }

        $this->apiProperties = $this->apiMapper()->preparePlaceOrderProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $submit = fn () => $this->apiAccount()->withApi()->placeOrder($this->apiProperties);
        $this->apiResponse = $isBinance ? $this->submitBinanceOrder($submit) : $submit();

        $finalResponse = new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlaceOrderResponse($this->apiResponse)
        );

        $this->order->updateSaving([
            'exchange_order_id' => $finalResponse->result['orderId'],
            'opened_at' => now(),
        ]);

        return $finalResponse;
    }

    /**
     * Place an algo order via Binance's Algo Order API.
     *
     * Since December 9, 2025, Binance migrated STOP_MARKET orders to this endpoint.
     * The response returns `algoId` instead of `orderId`.
     */
    public function apiPlaceAlgo(): ApiResponse
    {
        if ($this->order->opened_at !== null && $this->order->exchange_order_id === null) {
            return $this->reconcileBinancePlacement(true);
        }

        $this->apiProperties = $this->apiMapper()->preparePlaceAlgoOrderProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->submitBinanceOrder(fn () => $this->apiAccount()->withApi()->placeAlgoOrder($this->apiProperties));

        $finalResponse = new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlaceAlgoOrderResponse($this->apiResponse)
        );

        $this->order->updateSaving([
            'exchange_order_id' => $finalResponse->result['orderId'],
            'opened_at' => now(),
        ]);

        return $finalResponse;
    }

    private function reconcileBinancePlacement(bool $algo): ApiResponse
    {
        $response = $algo ? $this->apiQueryAlgo() : $this->apiQueryDefault();
        $orderId = $response->result['order_id'] ?? null;
        if ($orderId === null || $orderId === '') {
            throw new \RuntimeException('Uncertain Binance placement could not be reconciled.');
        }

        $this->order->updateSaving(['exchange_order_id' => (string) $orderId]);
        $response->result['orderId'] = (string) $orderId;

        return $response;
    }

    private function submitBinanceOrder(callable $submit): Response
    {
        FreezeMode::assertExternalTrafficAllowed('Order submission');
        $this->order->updateSaving(['opened_at' => now()]);

        try {
            return $submit();
        } catch (ValidationException|NonNotifiableException $exception) {
            $this->order->updateSaving(['opened_at' => null]);
            throw $exception;
        } catch (RequestException $exception) {
            $status = $exception->getResponse()?->getStatusCode();
            $error = json_decode((string) $exception->getResponse()?->getBody(), true);
            $code = (int) ($error['code'] ?? 0);
            $message = $error['msg'] ?? '';
            $unknownExecution = in_array($code, [-1000, -1006, -1007], true);
            $definiteRejection = ($status !== null && $status >= 400 && $status < 500 && $status !== 408 && ! $unknownExecution)
                || $code === -1008
                || ($status === 503 && in_array($message, ['Service Unavailable.', 'Internal error; unable to process your request. Please try again.'], true));

            if ($definiteRejection) {
                $this->order->updateSaving(['opened_at' => null]);
            }

            throw $exception;
        }
    }

    /**
     * Query an algo order via Binance's Algo Order API.
     */
    public function apiQueryAlgo(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareAlgoOrderQueryProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->queryAlgoOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveAlgoOrderQueryResponse($this->apiResponse)
        );
    }

    /**
     * Sync an algo order (query and update local record).
     */
    public function apiSyncAlgo(): ApiResponse
    {
        $apiResponse = $this->apiQueryAlgo();

        if ($this->isUnknownToExchange($apiResponse)) {
            return $apiResponse;
        }

        $this->updateSyncedAttributes([
            'status' => $apiResponse->result['status'],
            'quantity' => $this->resolveSyncedQuantity($apiResponse->result['quantity'] ?? null),
            'price' => $this->resolveSyncedPrice($apiResponse->result['price'] ?? null),
        ]);

        return $apiResponse;
    }

    // =========================================================================
    // KuCoin Stop Order Methods
    // =========================================================================

    /**
     * Query a stop order via KuCoin's Stop Orders API.
     */
    public function apiQueryStopOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareStopOrderQueryProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->getStopOrderDetail($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveStopOrderQueryResponse($this->apiResponse)
        );
    }

    /**
     * Sync a stop order (query and update local record).
     */
    public function apiSyncStopOrder(): ApiResponse
    {
        $apiResponse = $this->apiQueryStopOrder();

        if ($this->isUnknownToExchange($apiResponse)) {
            return $apiResponse;
        }

        $this->updateSyncedAttributes([
            'status' => $apiResponse->result['status'],
            'quantity' => $this->resolveSyncedQuantity($apiResponse->result['original_quantity'] ?? null),
            'price' => $this->resolveSyncedPrice($apiResponse->result['price'] ?? null),
        ]);

        return $apiResponse;
    }

    /**
     * Cancel a stop order via KuCoin's Stop Orders API.
     */
    public function apiCancelStopOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareStopOrderCancelProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->cancelStopOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveStopOrderCancelResponse($this->apiResponse)
        );
    }

    // =========================================================================
    // Bitget Plan Order Methods
    // =========================================================================

    /**
     * Place a plan order via Bitget's Plan Order API.
     */
    public function apiPlacePlanOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->preparePlacePlanOrderProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->placePlanOrder($this->apiProperties);

        $finalResponse = new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlacePlanOrderResponse($this->apiResponse)
        );

        $this->order->updateSaving([
            'exchange_order_id' => $finalResponse->result['orderId'],
            'opened_at' => now(),
        ]);

        return $finalResponse;
    }

    /**
     * Place a TP/SL order via Bitget's place-pos-tpsl endpoint.
     *
     * Uses place-pos-tpsl with only the relevant TP or SL parameters
     * to create position-level orders (not partial). After placement,
     * queries the position to fetch the new order ID.
     */
    public function apiPlaceTpslOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->preparePlaceTpslOrderProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->placePosTpsl($this->apiProperties);

        $finalResponse = new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlaceTpslOrderResponse($this->apiResponse)
        );

        if ($finalResponse->result['success'] ?? false) {
            $returnedClientOrderId = $finalResponse->result['clientOid'] ?? null;
            $orderId = $finalResponse->result['orderId'] ?? null;

            if (is_string($returnedClientOrderId)
                && $returnedClientOrderId !== ''
                && $returnedClientOrderId !== $this->order->client_order_id) {
                $orderId = null;
            }

            if (! is_string($orderId) || $orderId === '') {
                $orderId = $this->fetchTpslOrderIdFromPosition();
            }

            $this->order->updateSaving([
                'exchange_order_id' => $orderId,
                'opened_at' => now(),
            ]);

            $finalResponse->result['orderId'] = $orderId;
        }

        return $finalResponse;
    }

    /**
     * Query a plan order via Bitget's Plan Order API.
     */
    public function apiQueryPlanOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->preparePlanOrderQueryProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->getPlanOrderDetail($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlanOrderQueryResponse(
                $this->apiResponse,
                (string) $this->order->exchange_order_id,
                (string) $this->order->type,
            )
        );
    }

    /**
     * Sync a plan order (query and update local record).
     *
     * For Bitget TPSL orders: First checks pending list, then history if not found.
     */
    public function apiSyncPlanOrder(): ApiResponse
    {
        $apiResponse = $this->apiQueryPlanOrder();

        // If not found in pending list, check history (order may be filled/cancelled)
        if (($apiResponse->result['status'] ?? '') === 'NOT_FOUND') {
            $apiResponse = $this->apiQueryPlanOrderHistory();
        }

        if ($this->isUnknownToExchange($apiResponse)) {
            return $apiResponse;
        }

        $this->updateSyncedAttributes([
            'status' => $apiResponse->result['status'],
            'quantity' => $this->resolveSyncedQuantity($apiResponse->result['quantity'] ?? null),
            'price' => $this->resolveSyncedPrice($apiResponse->result['price'] ?? null),
        ]);

        return $apiResponse;
    }

    /**
     * Query plan order history (for filled/cancelled orders not in pending list).
     */
    public function apiQueryPlanOrderHistory(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->preparePlanOrderQueryProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->getPlanOrderHistory($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlanOrderQueryResponse(
                $this->apiResponse,
                (string) $this->order->exchange_order_id,
                (string) $this->order->type,
            )
        );
    }

    /**
     * Cancel a plan order via Bitget's Plan Order API.
     */
    public function apiCancelPlanOrder(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->preparePlanOrderCancelProperties($this->order);
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->cancelPlanOrder($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolvePlanOrderCancelResponse($this->apiResponse)
        );
    }

    /**
     * Modify TP/SL order trigger price via Bitget's position TP/SL API.
     *
     * Used when WAP changes and stop prices need recalculation.
     * Only applicable for Bitget orders placed via place-pos-tpsl endpoint.
     *
     * @param  string  $newTriggerPrice  The new trigger price for this TP or SL order
     */
    public function apiModifyTpsl(string $newTriggerPrice, ?string $quantity = null): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareModifyTpslOrderProperties(
            $this->order,
            $newTriggerPrice,
            $quantity,
        );
        $this->apiProperties->set('account', $this->apiAccount());
        $this->apiResponse = $this->apiAccount()->withApi()->modifyTpslOrder($this->apiProperties);

        $finalResponse = new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveModifyTpslOrderResponse($this->apiResponse)
        );

        // Update local price on success
        if ($finalResponse->result['success'] ?? false) {
            $this->order->updateSaving([
                'price' => $newTriggerPrice,
            ]);
        }

        return $finalResponse;
    }

    /**
     * Resolve the price to write on sync, preserving the stored value when
     * the exchange returns null/empty/zero.
     *
     * Cancelled algo orders on some exchanges (notably Binance) echo back
     * `price=0` because the exchange no longer carries the trigger on a
     * cancelled record. Writing that 0 erases the original trigger price
     * from our DB and destroys the audit trail. Since no legitimately
     * synced order on our workflow ever resolves to a 0 price (LIMIT / TP
     * / SL all have a real price; MARKET is excluded from syncable), a
     * zero incoming value is always a "exchange-dropped" signal — keep
     * what we had.
     *
     * A positive incoming price is passed through `api_format_price` so the
     * stored value is tick-aligned against the symbol's current precision,
     * matching the contract enforced on the outbound (place/modify) path.
     */
    public function resolveSyncedPrice(mixed $incoming): mixed
    {
        if (! Math::isPositive($incoming)) {
            return $this->order->price;
        }

        return api_format_price((string) $incoming, $this->order->position->exchangeSymbol);
    }

    /**
     * Normalize an incoming quantity before persisting it on sync. A null or
     * non-numeric payload keeps the DB value (sync responses occasionally
     * omit the field, e.g. KuCoin plan orders in certain states). A numeric
     * payload — including legitimate zero, such as Binance algo executedQty
     * for an unfilled STOP-MARKET with closePosition=true — is routed
     * through `api_format_quantity` so it lands on the symbol's lot grid,
     * matching the outbound placement contract.
     */
    public function resolveSyncedQuantity(mixed $incoming): mixed
    {
        if ($incoming === null || ! is_numeric($incoming)) {
            return $this->order->quantity;
        }

        return api_format_quantity((string) $incoming, $this->order->position->exchangeSymbol);
    }

    /**
     * NOT_FOUND is a lookup result, never an order status.
     */
    private function isUnknownToExchange(ApiResponse $apiResponse): bool
    {
        if (($apiResponse->result['status'] ?? '') !== 'NOT_FOUND') {
            return false;
        }

        Log::channel('jobs')->warning('[ORDER-SYNC] NOT_FOUND on sync — leaving DB status untouched', [
            'order_id' => $this->order->id,
            'db_status' => $this->order->status,
            'exchange_order_id' => $this->order->exchange_order_id,
        ]);

        return true;
    }

    /**
     * Persist only meaningful exchange-state changes.
     *
     * Routine syncs run every five minutes. Saving an unchanged model would
     * refresh updated_at and make the drift checker's ten-minute quiet window
     * impossible to reach. Changed values still use the normal save path so
     * OrderObserver continues to dispatch correction and lifecycle work.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updateSyncedAttributes(array $attributes): void
    {
        $changedAttributes = [];

        foreach ($attributes as $attribute => $value) {
            if ($this->order->getAttribute($attribute) !== $value) {
                $changedAttributes[$attribute] = $value;
            }
        }

        if ($changedAttributes === []) {
            return;
        }

        $this->order->fill($changedAttributes)->save();
    }

    /**
     * Fetch the TP or SL order ID from position query.
     *
     * Used after place-pos-tpsl which doesn't return the order ID directly.
     */
    private function fetchTpslOrderIdFromPosition(): ?string
    {
        $account = $this->apiAccount();
        $mapper = $this->apiMapper();

        $properties = $mapper->prepareQueryPositionsProperties($account);
        $properties->set('account', $account);

        $response = $account->withApi()->getPositions($properties);
        $positions = $mapper->resolveQueryPositionsResponse($response);

        // Find our position by symbol and direction
        $symbol = $this->order->position->exchangeSymbol->parsed_trading_pair;
        $direction = $account->isHedgeMode()
            ? mb_strtoupper($this->order->position->direction)
            : 'BOTH';
        $key = "{$symbol}:{$direction}";

        $positionData = $positions[$key] ?? [];

        // Return the relevant ID based on order type
        $isStopLoss = in_array(mb_strtoupper(str_replace('-', '_', $this->order->type)), ['STOP_MARKET', 'STOP_LOSS'], true);

        return $isStopLoss
            ? ($positionData['stopLossId'] ?? null)
            : ($positionData['takeProfitId'] ?? null);
    }
}
