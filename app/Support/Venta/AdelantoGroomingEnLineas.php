<?php

declare(strict_types=1);

namespace App\Support\Venta;

use App\Models\ConsultaCargo;
use App\Models\ConsultaCargoLinea;
use Illuminate\Support\Collection;

/**
 * El adelanto de grooming puede repartirse en `descuento_monto` desde la pantalla de caja.
 * El checkout no debe volver a inyectar el mismo importe.
 */
final class AdelantoGroomingEnLineas
{
    /**
     * @param  list<array<string, mixed>>  $lineasSolicitadas
     * @param  Collection<string, ConsultaCargoLinea>  $cargoLineasById
     */
    public static function montoReflejado(
        array $lineasSolicitadas,
        float $adelantoTurno,
        float $igvPct,
        Collection $cargoLineasById,
    ): float {
        $adelantoTurno = round(max(0.0, $adelantoTurno), 2);
        if ($adelantoTurno < 0.01) {
            return 0.0;
        }

        $factor = 1 + max(0.0, $igvPct) / 100;
        $acumulado = 0.0;

        foreach ($lineasSolicitadas as $row) {
            $dm = max(0.0, round((float) (string) ($row['descuento_monto'] ?? 0), 2));
            $baseline = 0.0;

            $id = $row['consulta_cargo_linea_id'] ?? null;
            if (is_string($id) && $id !== '' && $cargoLineasById->has($id)) {
                $ln = $cargoLineasById->get($id);
                if ($ln instanceof ConsultaCargoLinea && $ln->relationLoaded('cargo') && $ln->cargo instanceof ConsultaCargo) {
                    $baseline = self::descuentoPrecuentaBrutoEnVenta($ln, $ln->cargo, $factor);
                }
            }

            $acumulado += max(0.0, round($dm - $baseline, 2));
        }

        return min($adelantoTurno, round($acumulado, 2));
    }

    public static function descuentoPrecuentaBrutoEnVenta(
        ConsultaCargoLinea $ln,
        ConsultaCargo $cargo,
        float $factorIgv,
    ): float {
        $descImporte = (float) (string) ($ln->descuento_importe ?? 0);
        if ($descImporte <= 0.0001) {
            return 0.0;
        }

        $storedGross = self::cargoPreciosSonBrutos($cargo);

        return $storedGross
            ? round($descImporte, 2)
            : round($descImporte * $factorIgv, 2);
    }

    /**
     * @see VentaDesdeCargoPrefill::cargoPreciosSonBrutos
     */
    public static function cargoPreciosSonBrutos(ConsultaCargo $cargo): bool
    {
        $suma = 0.0;
        foreach ($cargo->lineas as $linea) {
            $suma += max(
                0.0,
                (float) (string) $linea->cantidad * (float) (string) $linea->precio_unitario
                - (float) (string) ($linea->descuento_importe ?? 0),
            );
        }

        $suma = round($suma, 2);
        $total = round((float) (string) $cargo->total, 2);
        $sub = round((float) (string) $cargo->subtotal_sin_igv, 2);

        return abs($suma - $total) <= abs($suma - $sub);
    }
}