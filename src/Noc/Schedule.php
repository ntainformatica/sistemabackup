<?php

declare(strict_types=1);

/**
 * NOC v2 - calculo do ultimo horario esperado de um job (UTC).
 *
 * Tipos suportados (backup_job_catalog.schedule_type):
 * - daily  : todo dia em expected_start_time (fuso do job).
 * - weekly : nos dias ISO (1=segunda ... 7=domingo) listados em schedule_expr, ex.: "7" ou "1,3,5".
 * Qualquer outro tipo devolve null (o avaliador NAO alerta por atraso nesse caso).
 */
final class NocSchedule
{
    public static function lastExpectedStart(
        DateTimeImmutable $nowUtc,
        string $tz,
        string $type,
        ?string $expr,
        string $expectedTime
    ): ?DateTimeImmutable {
        $type = strtolower(trim($type));
        if ($type !== 'daily' && $type !== 'weekly') {
            return null;
        }

        try {
            $zone = new DateTimeZone($tz !== '' ? $tz : 'UTC');
        } catch (Exception $e) {
            return null;
        }

        $days = null;
        if ($type === 'weekly') {
            $days = self::parseWeekdays($expr);
            if ($days === null) {
                return null;
            }
        }

        $h = 0;
        $m = 0;
        $s = 0;
        $parsed = sscanf($expectedTime, '%d:%d:%d', $h, $m, $s);
        if ($parsed === null || $parsed < 2) {
            return null;
        }

        $local = $nowUtc->setTimezone($zone);
        $startOfDay = $local->setTime(0, 0, 0);

        for ($d = 0; $d <= 8; $d++) {
            $day = $startOfDay->modify('-' . $d . ' day');
            if ($days !== null && !in_array((int) $day->format('N'), $days, true)) {
                continue;
            }
            $candidate = $day->setTime((int) $h, (int) $m, (int) ($s ?? 0));
            if ($candidate <= $local) {
                return $candidate->setTimezone(new DateTimeZone('UTC'));
            }
        }

        return null;
    }

    /** @return list<int>|null */
    private static function parseWeekdays(?string $expr): ?array
    {
        if ($expr === null || trim($expr) === '') {
            return null;
        }
        $out = [];
        foreach (explode(',', $expr) as $part) {
            $part = trim($part);
            if (!preg_match('/^[1-7]$/', $part)) {
                return null;
            }
            $out[] = (int) $part;
        }
        return $out === [] ? null : $out;
    }
}
