<?php

declare(strict_types=1);

namespace Kraite\Core\Trading\Exchange;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Support\ApiDataMappers\Bitget\BitgetProductContext;
use Kraite\Core\Support\Math;
use Kraite\Core\Support\Proxies\ApiDataMapperProxy;
use Kraite\Core\Support\ValueObjects\ApiProperties;
use Kraite\Core\Support\ValueObjects\ApiResponse;
use Throwable;

final class PositionExchangeOperations
{
    private ApiProperties $apiProperties;

    private Response $apiResponse;

    public function __construct(private readonly Position $position) {}

    public function apiMapper(): ApiDataMapperProxy
    {
        return Exchange::forCanonical($this->position->account->apiSystem->canonical)->mapper();
    }

    /**
     * Update margin type for the position's symbol on the exchange.
     *
     * The margin mode is read from the account's margin_mode setting.
     * Each exchange's ApiDataMapper handles the conversion to exchange-specific format.
     */
    public function apiUpdateMarginType(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareUpdateMarginTypeProperties($this->position);
        $this->apiProperties->set('account', $this->position->account);
        $this->apiResponse = $this->position->account->withApi()->updateMarginType($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveUpdateMarginTypeResponse($this->apiResponse)
        );
    }

    // V4 ready.
    public function apiUpdateLeverageRatio(int $leverage): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareUpdateLeverageRatioProperties($this->position, $leverage);
        $this->apiProperties->set('account', $this->position->account);
        $this->apiResponse = $this->position->account->withApi()->changeInitialLeverage($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveUpdateLeverageRatioResponse($this->apiResponse)
        );
    }

    // V4 ready.
    public function apiCancelOpenOrders(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareCancelOrdersProperties($this->position);
        $this->apiProperties->set('account', $this->position->account);

        $this->apiResponse = $this->position->account->withApi()->cancelAllOpenOrders($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveCancelOrdersResponse($this->apiResponse)
        );
    }

    /**
     * Query the exchange's user-trade history for this position's symbol.
     *
     * Scoped to the symbol only (no orderId filter) so a manual close on the
     * exchange — where our TP is CANCELLED/EXPIRED and therefore
     * `profitOrder()` returns null — still returns the closing fill. The
     * caller picks the correct trade from the returned list.
     */
    public function apiQueryTokenTrades(): ApiResponse
    {
        $this->apiProperties = $this->apiMapper()->prepareQueryTokenTradesProperties($this->position);
        $this->apiProperties->set('account', $this->position->account);

        $this->apiResponse = $this->position->account->withApi()->accountTrades($this->apiProperties);

        return new ApiResponse(
            response: $this->apiResponse,
            result: $this->apiMapper()->resolveQueryTradeResponse($this->apiResponse, $this->position)
        );
    }

    /**
     * Build the local-truth attributes for a MARKET-CANCEL close order.
     *
     * Returns null when no known MARKET / LIMIT executions exist.
     *
     * Include partial executions even after their remainder is cancelled.
     * Fully filled legacy rows retain their existing quantity fallback.
     * Quantity that already left through a partial exit is not closed again.
     * When the ledger says that everything has left, the full entry size is
     * still attempted, because the exchange decides whether the side is flat.
     *
     * `position_side` is always set from `direction`. The Binance/Bybit/
     * Kucoin place-order mappers branch on `account->isHedgeMode()` and
     * either inject positionSide (hedge) or set reduceOnly=true (one-way),
     * so the same Order row is correct in both modes.
     *
     * @return array{type:string, side:string, position_side:string, quantity:string, position_id:int}|null
     */
    public function buildCloseOrderAttributes(): ?array
    {
        $remaining = $this->position->executedQuantity(lessExits: true);
        $filledQuantity = Math::add(
            Math::gt($remaining, '0', 8) ? $remaining : $this->position->executedQuantity(),
            '0',
            8,
        );

        if (! Math::gt($filledQuantity, '0')) {
            return null;
        }

        $direction = mb_strtoupper((string) $this->position->direction);
        $closeSide = $direction === 'LONG'
            ? $this->apiMapper()->sideType('SELL')
            : $this->apiMapper()->sideType('BUY');

        return [
            'type' => 'MARKET-CANCEL',
            'side' => $closeSide,
            'position_side' => $direction,
            'quantity' => $filledQuantity,
            'position_id' => $this->position->id,
        ];
    }

    /**
     * Close the position on the exchange via a reduceOnly MARKET-CANCEL
     * built from local DB truth.
     *
     * Bitget routes through its dedicated flash-close endpoint
     * (`apiCloseBitget`). Every other exchange shares this Binance-shaped
     * path. We do NOT pre-query the exchange's positions endpoint here —
     * the REST snapshot lags the WS trade ledger by 5-20s under load,
     * and a stale empty response previously caused this method to skip
     * the close silently and leave a residual on the exchange (Position
     * #577 TONUSDT, 2026-05-06). The local DB is updated by
     * `ProcessUserDataEventJob` from the user-data WS push, which lands
     * before the positions endpoint catches up.
     *
     * Binance's -2022 ReduceOnly rejection is ambiguous. The caller accepts
     * it as an idempotent close only after two valid position reads confirm
     * the exact side is flat.
     */
    public function apiClose(): ApiResponse
    {
        if ($this->position->account->apiSystem->canonical === 'bitget') {
            return $this->apiCloseBitget();
        }

        foreach ($this->position->orders()
            ->whereIn('type', ['MARKET', 'LIMIT'])
            ->where('status', '!=', 'FILLED')
            ->whereNotNull('exchange_order_id')->get() as $entryOrder) {
            $entryOrder->refreshFilledQuantity();
        }

        // A missing exit execution must never block an emergency close. The
        // recorded exit quantity is used when the exchange cannot be read.
        foreach ($this->position->orders()
            ->whereIn('type', ['PROFIT-LIMIT', 'PROFIT-MARKET'])
            ->where('status', '!=', 'FILLED')
            ->whereNotNull('exchange_order_id')->get() as $exitOrder) {
            try {
                $exitOrder->refreshFilledQuantity();
            } catch (Throwable $e) {
                Log::channel('jobs')->warning('[POSITION-CLOSE] Exit execution unavailable, using the recorded quantity', [
                    'position_id' => $this->position->id,
                    'order_id' => $exitOrder->id,
                    'error' => $e::class,
                ]);
            }
        }

        $attributes = $this->buildCloseOrderAttributes();

        if ($attributes === null) {
            return new ApiResponse;
        }

        $order = $this->position->orders()
            ->where('type', 'MARKET-CANCEL')
            ->whereNotIn('status', ['CANCELLED', 'EXPIRED', 'REJECTED'])
            ->latest('id')->first() ?? Order::createForPosition($attributes);

        try {
            $apiResponse = $order->exchange_order_id === null ? $order->apiPlace() : new ApiResponse;
        } catch (Throwable $e) {
            // Speculative Order::create above already wrote a NEW row to
            // the local DB. apiPlace throws when the exchange rejects
            // (e.g. -2022 / 22002). The caller reconciles that rejection
            // before deciding whether it is an `already_closed=true` success.
            // Without this cleanup the local row sits forever as a NEW
            // MARKET-CANCEL with no exchange_order_id, an orphan that
            // never syncs and clutters the orders table on every
            // TP-fill close path.
            if ($order->opened_at === null) {
                $order->delete();
            }

            throw $e;
        }

        $order->apiSync();
        $order->refresh();

        if ($order->price !== null && $order->status === 'FILLED') {
            $this->position->updateSaving(['closing_price' => $order->price]);
        }

        $order->updateSaving([
            'reference_price' => $order->price,
            'reference_quantity' => $order->quantity,
            'reference_status' => $order->status,
        ]);

        return $apiResponse;
    }

    /**
     * Close position using BitGet's flash close endpoint.
     *
     * BitGet has a dedicated endpoint for closing positions that's simpler
     * and more reliable than placing a market order with proper parameters.
     *
     * @see https://www.bitget.com/api-doc/contract/trade/Flash-Close-Position
     */
    public function apiCloseBitget(): ApiResponse
    {
        $context = BitgetProductContext::fromQuote($this->position->exchangeSymbol->quote);

        $this->apiProperties = new ApiProperties;
        $this->apiProperties->set('relatable', $this->position);
        $this->apiProperties->set('options.symbol', $this->position->exchangeSymbol->asset);
        $this->apiProperties->set('options.productType', $context->productType);
        $this->apiProperties->set('account', $this->position->account);

        // holdSide is HEDGE-only — required to disambiguate the LONG vs
        // SHORT slot when flash-closing. ONE-WAY has a single slot per
        // symbol; sending holdSide is rejected.
        if ($this->position->account->isHedgeMode()) {
            $this->apiProperties->set('options.holdSide', mb_strtolower($this->position->direction));
        }

        $this->apiResponse = $this->position->account->withApi()->flashClosePosition($this->apiProperties);

        $body = json_decode((string) $this->apiResponse->getBody(), associative: true);
        $utaList = $body['data']['list'] ?? null;
        $successList = is_array($utaList)
            ? array_values(array_filter(
                $utaList,
                static fn (array $result): bool => in_array((string) ($result['code'] ?? ''), ['', '00000'], true),
            ))
            : ($body['data']['successList'] ?? []);
        $failureList = is_array($utaList)
            ? array_values(array_filter(
                $utaList,
                static fn (array $result): bool => ! in_array((string) ($result['code'] ?? ''), ['', '00000'], true),
            ))
            : ($body['data']['failureList'] ?? []);
        $success = ($body['code'] ?? '') === '00000'
            && (! is_array($utaList) || ($successList !== [] && $failureList === []));

        // Query the flash close order to get the fill price for closing_price
        if (! empty($successList)) {
            $orderId = $successList[0]['orderId'] ?? null;
            if ($orderId) {
                $this->setClosingPriceFromBitgetOrder($orderId);
            }
        }

        return new ApiResponse(
            response: $this->apiResponse,
            result: [
                'success' => $success,
                'successList' => $successList,
                'failureList' => $failureList,
            ]
        );
    }

    /**
     * Query a BitGet order and set the closing_price from its fill price.
     */
    private function setClosingPriceFromBitgetOrder(string $orderId): void
    {
        try {
            $context = BitgetProductContext::fromQuote($this->position->exchangeSymbol->quote);

            $queryProperties = new ApiProperties;
            $queryProperties->set('relatable', $this->position);
            $queryProperties->set('options.symbol', $this->position->exchangeSymbol->asset);
            $queryProperties->set('options.productType', $context->productType);
            $queryProperties->set('options.orderId', $orderId);
            $queryProperties->set('account', $this->position->account);

            $orderResponse = $this->position->account->withApi()->getOrderDetail($queryProperties);
            $orderBody = json_decode((string) $orderResponse->getBody(), associative: true);

            // BitGet returns priceAvg for filled market orders
            $fillPrice = $orderBody['data']['priceAvg']
                ?? $orderBody['data']['avgPrice']
                ?? $orderBody['data']['price']
                ?? null;

            if ($fillPrice !== null && $fillPrice !== '' && Math::gt((string) $fillPrice, '0')) {
                $this->position->updateSaving(['closing_price' => $fillPrice]);
            }
        } catch (Throwable $e) {
            // Log but don't fail - closing_price is nice to have
            info("Failed to get closing price for BitGet position {$this->position->id}: ".$e->getMessage());
        }
    }
}
