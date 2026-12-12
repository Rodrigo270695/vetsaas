<?php

declare(strict_types=1);

namespace App\Support\Clinica;

use App\Models\Consulta;
use App\Models\ControlClinico;
use App\Models\Paciente;
use Illuminate\Support\Carbon;

/**
 * El peso del encabezado del historial es pacientes.peso_kg.
 * Lo alinea con el peso más reciente de una consulta o un control.
 */
final class PacientePesoDesdeAtencion
{
    public static function sync(Paciente $paciente): void
    {
        $consulta = Consulta::query()
            ->whereHas('historiaClinica', fn ($q) => $q->where('paciente_id', $paciente->id))
            ->whereNotNull('peso_kg')
            ->orderByDesc('atendido_at')
            ->first(['peso_kg', 'atendido_at']);

        $control = ControlClinico::query()
            ->where('paciente_id', $paciente->id)
            ->whereNotNull('peso_kg')
            ->orderByDesc('atendido_at')
            ->first(['peso_kg', 'atendido_at']);

        $ganador = self::masReciente($consulta, $control);
        if ($ganador === null) {
            return;
        }

        $nuevo = number_format((float) $ganador->peso_kg, 3, '.', '');
        $actual = $paciente->peso_kg === null || trim((string) $paciente->peso_kg) === ''
            ? null
            : number_format((float) $paciente->peso_kg, 3, '.', '');

        if ($actual === $nuevo) {
            return;
        }

        $paciente->forceFill(['peso_kg' => $nuevo])->save();
    }

    private static function masReciente(?Consulta $consulta, ?ControlClinico $control): Consulta|ControlClinico|null
    {
        if ($consulta === null) {
            return $control;
        }
        if ($control === null) {
            return $consulta;
        }

        $consultaAt = $consulta->atendido_at instanceof Carbon ? $consulta->atendido_at : Carbon::parse((string) $consulta->atendido_at);
        $controlAt = $control->atendido_at instanceof Carbon ? $control->atendido_at : Carbon::parse((string) $control->atendido_at);

        return $controlAt->greaterThan($consultaAt) ? $control : $consulta;
    }
}
