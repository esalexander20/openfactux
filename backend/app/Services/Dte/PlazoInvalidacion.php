<?php

namespace App\Services\Dte;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/** Last moment a sealed document may be invalidated (rules in config('hacienda.invalidacion')). */
class PlazoInvalidacion
{
    public const TZ = 'America/El_Salvador';

    /** null when the type has no rule (cannot be invalidated from the app). */
    public static function vence(string $tipo, CarbonInterface $sello): ?Carbon
    {
        $regla = config("hacienda.invalidacion.plazos.$tipo");
        if (! $regla) {
            return null;
        }
        $s = Carbon::instance($sello)->setTimezone(self::TZ);

        if (isset($regla['meses'])) {
            return $s->copy()->addMonthsNoOverflow((int) $regla['meses'])->endOfDay();
        }

        $asuetos = (array) config('hacienda.invalidacion.asuetos', []);
        $d = $s->copy()->startOfMonth()->addMonthNoOverflow();
        for ($n = 0; ; $d->addDay()) {
            if (! $d->isWeekend() && ! in_array($d->format('Y-m-d'), $asuetos, true) && ++$n === (int) $regla['dia_habil_mes_siguiente']) {
                return $d->endOfDay();
            }
        }
    }
}
