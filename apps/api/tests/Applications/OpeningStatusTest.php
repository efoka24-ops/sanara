<?php
declare(strict_types=1);

namespace Sanara\Tests\Applications;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Sanara\Modules\Applications\OpeningStatus;

/** T155 : ouvert ou fermé selon l'heure locale du pays, et prochaine ouverture. */
final class OpeningStatusTest extends TestCase
{
    /** Lundi à vendredi 8 h - 18 h, samedi 9 h - 13 h, dimanche fermé. */
    private const WEEK = [[1, '08:00', '18:00'], [2, '08:00', '18:00'], [3, '08:00', '18:00'], [4, '08:00', '18:00'], [5, '08:00', '18:00'], [6, '09:00', '13:00']];

    private function at(string $utc, ?array $week = self::WEEK, string $zone = 'Africa/Douala', array $holidays = []): array
    {
        return OpeningStatus::at($week, new DateTimeImmutable($utc, new DateTimeZone('UTC')), $zone, $holidays);
    }

    public function testOpeningAndClosingFollowTheLocalClock(): void
    {
        // Douala est à UTC+1 : 07:00 UTC = 08:00 sur place.
        $this->assertSame(['open' => true, 'closes' => '18:00', 'next_opening' => null], $this->at('2026-11-27 07:00'));
        $this->assertSame(['open' => false, 'closes' => null, 'next_opening' => ['weekday' => 5, 'opens' => '08:00', 'in_days' => 0]], $this->at('2026-11-27 06:59'));
        $this->assertFalse($this->at('2026-11-27 17:00')['open'], 'fermée à l’heure de fermeture');
        $this->assertTrue($this->at('2026-11-27 16:59')['open']);
        $this->assertFalse($this->at('2026-11-27 07:00', self::WEEK, 'UTC')['open']);
    }

    public function testNextOpeningSkipsClosedDaysAndCrossesTheWeek(): void
    {
        // Samedi après-midi : dimanche fermé, réouverture lundi.
        $this->assertSame(['weekday' => 1, 'opens' => '08:00', 'in_days' => 2], $this->at('2026-11-28 14:00')['next_opening']);
        // Un seul jour d'ouverture : la semaine suivante.
        $this->assertSame(['weekday' => 5, 'opens' => '08:00', 'in_days' => 7], $this->at('2026-11-27 20:00', [[5, '08:00', '18:00']])['next_opening']);
        // La date locale fait foi : vendredi 23:30 UTC est déjà samedi à Douala.
        $this->assertSame(['weekday' => 6, 'opens' => '09:00', 'in_days' => 0], $this->at('2026-11-27 23:30')['next_opening']);
    }

    public function testUnknownHoursAreNotReportedAsClosed(): void
    {
        $unknown = ['open' => null, 'closes' => null, 'next_opening' => null];
        $this->assertSame($unknown, $this->at('2026-11-27 10:00', null));
        $this->assertSame(['open' => false, 'closes' => null, 'next_opening' => null], $this->at('2026-11-27 10:00', []), 'fermée tous les jours');
    }

    public function testT155AHolidayClosesThePharmacyEvenDuringUsualHours(): void
    {
        $holidays = [['month' => 5, 'day' => 1]];
        // Vendredi 1er mai 2026 à Douala, en pleines heures d'ouverture habituelles.
        $this->assertFalse($this->at('2026-05-01 10:00', self::WEEK, 'Africa/Douala', $holidays)['open'], 'jour férié : fermée même pendant les horaires habituels');
        $this->assertTrue($this->at('2026-05-01 10:00', self::WEEK, 'Africa/Douala', [])['open'], 'sans la liste de jours fériés, comportement inchangé');
        // Le lendemain (2 mai, samedi), horaires habituels : ouverte normalement.
        $this->assertSame(['weekday' => 6, 'opens' => '09:00', 'in_days' => 1], $this->at('2026-05-01 10:00', self::WEEK, 'Africa/Douala', $holidays)['next_opening']);
        // La date locale fait foi, pas la date UTC : 30 avril 23:30 UTC est déjà le 1er mai à Douala (UTC+1).
        $this->assertFalse($this->at('2026-04-30 23:30', self::WEEK, 'Africa/Douala', $holidays)['open']);
    }

    public function testCameroonFixedHolidaysAreSeeded(): void
    {
        $db = \Sanara\Tests\Support\TestDb::create();
        \Sanara\Common\Persistence\Seeder::platformDefaults($db);
        $days = array_map(static fn (array $h) => sprintf('%02d-%02d', $h['month'], $h['day']), \Sanara\Modules\Applications\HolidayCalendar::forCountry($db, 'CM'));
        $this->assertSame(['01-01', '02-11', '05-01', '05-20', '08-15', '12-25'], $days);
        // Fête nationale, mercredi 20 mai 2026 à 10 h : fermée malgré les horaires habituels.
        $this->assertFalse($this->at('2026-05-20 09:00', self::WEEK, 'Africa/Douala', \Sanara\Modules\Applications\HolidayCalendar::forCountry($db, 'CM'))['open']);
    }
}
