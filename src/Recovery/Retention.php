<?php

declare(strict_types=1);

namespace CCS\Recovery;

use DateTimeImmutable;
use DateTimeZone;

final class Retention
{
    /** @param list<string> $ids
     * @return list<string>
     */
    public static function expired(array $ids, DateTimeImmutable $now, int $days = 30, int $weeks = 12, int $months = 12, bool $keepIntraday = false): array
    {
        if (min($days,$weeks,$months) < 1) {
            throw new \InvalidArgumentException('Backup retention intervals must be positive.');
        }
        rsort($ids, SORT_STRING);
        $utc = new DateTimeZone('UTC');
        $now = $now->setTimezone($utc);
        $used = [];
        $expired = [];
        foreach ($ids as $id) {
            ObjectStore::checkId($id);
            $date = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', substr($id, 0, 16), $utc);
            if (!$date || $date > $now) {
                continue;
            }
            $keep = $keepIntraday && $date > $now->modify('-1 day');
            foreach (['Ymd'=>"$days days",'o-W'=>"$weeks weeks",'Y-m'=>"$months months"] as $format=>$span) {
                $period = $format . ':' . $date->format($format);
                if ($date > $now->modify("-$span") && !isset($used[$period])) {
                    $keep = true;
                    $used[$period] = true;
                }
            }
            if (!$keep && $id !== $ids[0]) {
                $expired[] = $id;
            }
        }
        return $expired;
    }
}
