<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CurrencyFetcherService
{
    private const TIMEOUT         = 8;
    private const CONNECT_TIMEOUT = 5;

    /**
     * Tasa propia: lee la página del BCV cada 5 min desde el VPS (/var/www/tasa-bcv). Null si falla o si lleva más de
     * 6 horas sin confirmarse; entonces siguen las fuentes de respaldo.
     */
    private function fetchPropia(string $ruta): ?float
    {
        try {
            $r = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get("https://tasa.synti.dev/v1/{$ruta}/oficial");

            $rate = (float) ($r->json('promedio') ?? 0);
            $confirmada = $r->json('fechaActualizacion');
            if ($r->successful() && $rate > 10 && $rate < 10000
                && $confirmada && Carbon::parse($confirmada)->gt(now()->subHours(6))) {
                return $rate;
            }
            Log::warning('[CurrencyFetcher] tasa.synti.dev descartada', ['ruta' => $ruta, 'status' => $r->status(), 'rate' => $rate]);
        } catch (\Throwable $e) {
            Log::warning('[CurrencyFetcher] FAIL tasa.synti.dev: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Obtiene tasa USD (BCV oficial) desde múltiples fuentes en orden de prioridad.
     *
     * @return array{success: bool, rate: float|null, source: string}
     */
    public function fetchUSD(): array
    {
        // FUENTE 1: la propia
        if (($rate = $this->fetchPropia('dolares')) !== null) {
            return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
        }

        // FUENTE 2: dolarapi.com — BCV oficial
        try {
            $r = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get('https://ve.dolarapi.com/v1/dolares/oficial');

            if ($r->successful()) {
                $rate = (float) ($r->json('promedio') ?? 0);
                if ($rate > 10 && $rate < 10000) {
                    Log::info('[CurrencyFetcher] USD OK via dolarapi', ['rate' => $rate]);
                    return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CurrencyFetcher] USD FAIL dolarapi: ' . $e->getMessage());
        }

        // FUENTE 3: brecha-cambiaria.com
        try {
            $r = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get('https://brecha-cambiaria.com/api/prices');

            if ($r->successful()) {
                $rate = (float) ($r->json('bcv_usd') ?? 0);
                if ($rate > 10 && $rate < 10000) {
                    Log::info('[CurrencyFetcher] USD OK via brecha-cambiaria', ['rate' => $rate]);
                    return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CurrencyFetcher] USD FAIL brecha-cambiaria: ' . $e->getMessage());
        }

        Log::error('[CurrencyFetcher] USD FAIL todas las fuentes — se requiere tasa manual');
        return ['success' => false, 'rate' => null, 'source' => 'all_failed'];
    }

    /**
     * Obtiene tasa EUR (BCV oficial) desde múltiples fuentes en orden de prioridad.
     *
     * @return array{success: bool, rate: float|null, source: string}
     */
    public function fetchEUR(): array
    {
        // FUENTE 1: la propia
        if (($rate = $this->fetchPropia('euros')) !== null) {
            return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
        }

        // FUENTE 2: dolarapi.com — array de monedas, buscar 'euro'
        try {
            $r = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get('https://ve.dolarapi.com/v1/dolares');

            if ($r->successful()) {
                $euro = collect($r->json())->firstWhere('fuente', 'euro');
                $rate = (float) ($euro['promedio'] ?? 0);
                if ($rate > 10 && $rate < 10000) {
                    Log::info('[CurrencyFetcher] EUR OK via dolarapi', ['rate' => $rate]);
                    return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CurrencyFetcher] EUR FAIL dolarapi: ' . $e->getMessage());
        }

        // FUENTE 3: brecha-cambiaria.com
        try {
            $r = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->acceptJson()
                ->get('https://brecha-cambiaria.com/api/prices');

            if ($r->successful()) {
                $rate = (float) ($r->json('bcv_eur') ?? 0);
                if ($rate > 10 && $rate < 10000) {
                    Log::info('[CurrencyFetcher] EUR OK via brecha-cambiaria', ['rate' => $rate]);
                    return ['success' => true, 'rate' => $rate, 'source' => 'bcv'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CurrencyFetcher] EUR FAIL brecha-cambiaria: ' . $e->getMessage());
        }

        Log::error('[CurrencyFetcher] EUR FAIL todas las fuentes');
        return ['success' => false, 'rate' => null, 'source' => 'all_failed'];
    }
}
