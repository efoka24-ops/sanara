<?php
declare(strict_types=1);

namespace Sanara\Modules\Applications;

use Sanara\Common\Clock;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Persistence\Db;

/**
 * US18 : lecture publique cross-tenant de la table de projection `public_pharmacies`.
 * Lecture volontairement en dehors de TenantDb : ce service sert un visiteur anonyme
 * qui doit voir les pharmacies visibles de TOUTES les pharmacies, pas une seule.
 * La table reste listée dans TenantTables::SCOPED pour que les écritures (une par
 * pharmacie, déclenchées par les changements de visibilité/horaires de cette pharmacie)
 * passent par TenantDb et restent isolées comme toute donnée tenant.
 */
final class PublicPharmacyService
{
    private const PLACES = ['country' => 'country_code', 'region' => 'region', 'department' => 'department', 'city' => 'city', 'district' => 'district'];
    private const FALLBACK_ZONE = 'Africa/Douala';
    /** @var array<string, list<array{month: int, day: int}>> */
    private array $holidaysCache = [];

    public function __construct(private readonly Db $db, private readonly Clock $clock, private readonly ?\Sanara\Common\Storage\EncryptedStorage $storage = null)
    {
    }

    /** @return list<array{month: int, day: int}> */
    private function holidays(string $countryCode): array
    {
        return $this->holidaysCache[$countryCode] ??= HolidayCalendar::forCountry($this->db, $countryCode);
    }

    /**
     * Filtres : q, country, region, department, city, district, bbox (« ouest,sud,est,nord »), open,
     * duty (tonight, week, weekend).
     * Les distances partent de la position (lat, lng) ou, à défaut, d'un quartier saisi (near).
     *
     * @param array<string, mixed> $query paramètres de la requête
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int, origin: ?string}
     */
    public function search(array $query): array
    {
        $text = static fn (string $k): string => is_string($query[$k] ?? null) ? trim($query[$k]) : '';
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $position = $this->position($text('lat'), $text('lng'));
        $period = $text('duty');
        if ($period !== '' && !in_array($period, DutyCalendar::PERIODS, true)) {
            throw new ApiException('validation_failed', 422, ['fields' => ['duty' => 'unknown']]);
        }

        // Une pharmacie non publiée ou suspendue n'est jamais rendue, quels que soient les paramètres.
        $where = ['p.visible = ?'];
        $params = [1];
        foreach (self::PLACES as $key => $column) {
            if ($text($key) !== '') {
                $where[] = "p.$column = ?";
                $params[] = $text($key);
            }
        }
        if ($text('q') !== '') {
            $columns = ['pharmacy_name', 'city', 'district', 'department', 'region'];
            $where[] = '(' . implode(' OR ', array_map(static fn (string $c) => "LOWER(p.$c) LIKE ? ESCAPE '!'", $columns)) . ')';
            $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text('q'))) . '%';
            array_push($params, ...array_fill(0, count($columns), $term));
        }
        if ($text('bbox') !== '') {
            [$west, $south, $east, $north] = $this->box($text('bbox'));
            $where[] = 'p.longitude BETWEEN ? AND ? AND p.latitude BETWEEN ? AND ?';
            array_push($params, $west, $east, $south, $north);
        }

        $rows = $this->rows($where, $params);

        $origin = $position !== null ? 'position' : null;
        if ($position === null && $text('near') !== '') {
            $position = $this->districtCentre($text('near'), $text('city'));
            $origin = $position !== null ? 'district' : null;
        }

        $items = [];
        $insurance = mb_strtolower($text('insurance'));
        foreach ($rows as $r) {
            if ($insurance !== '' && !in_array($insurance, array_map('mb_strtolower', json_decode((string) $r['insurances'], true) ?? []), true)) {
                continue;
            }
            $item = $this->present($r, $period);
            if ((!empty($query['open']) && $item['open'] !== true) || ($period !== '' && $item['duty'] === null)) {
                continue;
            }
            $item['distance_m'] = $position !== null && $item['latitude'] !== null && $item['longitude'] !== null
                ? $this->metres($position, [$item['latitude'], $item['longitude']])
                : null;
            $items[] = $item;
        }

        // Les plus proches d'abord ; sans distance, ordre alphabétique après les autres.
        usort($items, static fn (array $a, array $b) => [$a['distance_m'] ?? PHP_INT_MAX, mb_strtolower((string) $a['pharmacy_name'])]
            <=> [$b['distance_m'] ?? PHP_INT_MAX, mb_strtolower((string) $b['pharmacy_name'])]);

        return ['items' => array_slice($items, $offset, $limit), 'total' => count($items), 'limit' => $limit, 'offset' => $offset, 'origin' => $origin];
    }

    /**
     * US19 : fiche d'une pharmacie publiée.
     *
     * @return array<string, mixed>
     */
    public function find(string $id): array
    {
        $r = $this->rows(['p.visible = ?', 'p.id = ?'], [1, $id])[0] ?? throw new ApiException('not_found', 404);
        $zone = (string) ($r['timezone'] ?? self::FALLBACK_ZONE);
        $now = $this->clock->now();
        $duties = [];
        foreach (json_decode((string) $r['duties'], true) ?? [] as $period) {
            $next = DutyCalendar::next([$period], $now, $zone);
            if ($next !== null && count($duties) < 5) {
                $duties[] = $next;
            }
        }
        $week = $r['hours'] === null ? null : array_map(
            static fn (array $d) => ['weekday' => $d[0], 'opens' => $d[1], 'closes' => $d[2]],
            json_decode((string) $r['hours'], true),
        );
        $since = $this->clock->stamp($this->clock->now()->modify('-45 seconds'));
        $online = $this->db->one(
            "SELECT COUNT(*) AS n FROM presence p JOIN users u ON u.id = p.user_id JOIN public_pharmacies pp ON pp.tenant_id = p.tenant_id
             WHERE pp.id = ? AND p.available = 1 AND p.last_seen_at >= ? AND u.role_code IN ('owner', 'pharmacist') AND u.status = 'active'",
            [$id, $since],
        );
        $photos = array_map(static fn (string $photo) => "/public/pharmacies/$id/photos/$photo", json_decode((string) $r['photos'], true) ?? []);
        return $this->present($r, '') + [
            'pharmacist_online' => (int) ($online['n'] ?? 0) > 0, 'photos' => $photos,
            'distance_m' => null, 'week' => $week, 'duties' => $duties, 'email' => $r['email'],
            'services' => json_decode((string) $r['services'], true) ?? [],
            'insurances' => json_decode((string) $r['insurances'], true) ?? [],
            'accepts_requests' => $this->acceptsRequests($id),
        ];
    }

    /** T286 (A11) : la pharmacie reçoit-elle les ordonnances en ligne ? Oui tant qu'elle n'a rien choisi. */
    private function acceptsRequests(string $publicId): bool
    {
        $r = $this->db->one("SELECT s.setting_value FROM tenant_settings s JOIN public_pharmacies p ON p.tenant_id = s.tenant_id WHERE p.id = ? AND s.setting_key = 'accept_requests'", [$publicId]);
        return $r === null || json_decode((string) $r['setting_value'], true) !== false;
    }

    /** @param list<string> $where @param list<mixed> $params @return list<array<string, mixed>> */
    private function rows(array $where, array $params): array
    {
        return $this->db->all(
            'SELECT p.id, p.pharmacy_name, p.country_code, p.region, p.department, p.city, p.district, p.address, p.phone,'
            . ' p.latitude, p.longitude, p.hours, p.duties, p.services, p.insurances, p.email, p.photos, c.timezone'
            . ' FROM public_pharmacies p LEFT JOIN countries c ON c.code = p.country_code'
            . ' WHERE ' . implode(' AND ', $where),
            $params,
        );
    }

    /**
     * Forme publique d'une ligne : statut d'ouverture et garde à l'heure du pays.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(array $r, string $period): array
    {
        $zone = (string) ($r['timezone'] ?? self::FALLBACK_ZONE);
        $now = $this->clock->now();
        $periods = json_decode((string) $r['duties'], true) ?? [];
        $status = OpeningStatus::at($r['hours'] === null ? null : json_decode((string) $r['hours'], true), $now, $zone, $this->holidays((string) $r['country_code']));
        $duty = DutyCalendar::next($periods, $now, $zone, $period === '' ? null : DutyCalendar::window($period, $now, $zone));
        $tonight = DutyCalendar::next($periods, $now, $zone, DutyCalendar::window('tonight', $now, $zone));
        $current = DutyCalendar::next($periods, $now, $zone);
        $badge = ($current['now'] ?? false) ? 'now' : ($tonight !== null ? 'tonight' : null);

        $r['latitude'] = $r['latitude'] === null ? null : (float) $r['latitude'];
        $r['longitude'] = $r['longitude'] === null ? null : (float) $r['longitude'];
        unset($r['hours'], $r['duties'], $r['services'], $r['insurances'], $r['email'], $r['photos'], $r['timezone']);
        return $r + $status + ['duty' => $duty, 'duty_badge' => $badge];
    }

    /**
     * Photo d'une pharmacie publiée : la pharmacie est celle de la fiche, jamais une autre.
     *
     * @return array{bytes: string, mime: string}
     */
    public function photo(string $id, string $photoId): array
    {
        $row = $this->db->one(
            'SELECT ph.storage_id, ph.mime FROM pharmacy_photos ph JOIN public_pharmacies p ON p.tenant_id = ph.tenant_id WHERE p.id = ? AND p.visible = ? AND ph.id = ?',
            [$id, 1, $photoId],
        ) ?? throw new ApiException('not_found', 404);
        return ['bytes' => ($this->storage ?? throw new ApiException('not_found', 404))->get((string) $row['storage_id']), 'mime' => (string) $row['mime']];
    }

    /**
     * Assurances acceptées par au moins une pharmacie publiée, pour le filtre de la recherche.
     *
     * @return list<string>
     */
    public function insurances(): array
    {
        $names = [];
        foreach ($this->db->all("SELECT insurances FROM public_pharmacies WHERE visible = ? AND insurances IS NOT NULL", [1]) as $r) {
            foreach (json_decode((string) $r['insurances'], true) ?? [] as $name) {
                $names[mb_strtolower((string) $name)] ??= (string) $name;
            }
        }
        $out = array_values($names);
        sort($out, SORT_FLAG_CASE | SORT_STRING);
        return $out;
    }

    /**
     * T147 : lieux où au moins une pharmacie est publiée, pour les listes en cascade.
     *
     * @return list<array<string, mixed>>
     */
    public function places(): array
    {
        $rows = $this->db->all(
            'SELECT country_code, region, department, city, district, COUNT(*) AS pharmacies FROM public_pharmacies'
            . " WHERE visible = ? AND region <> '' GROUP BY country_code, region, department, city, district"
            . ' ORDER BY country_code, region, department, city, district',
            [1],
        );
        return array_map(static function (array $r): array {
            $r['pharmacies'] = (int) $r['pharmacies'];
            return $r;
        }, $rows);
    }

    /**
     * T147 : référentiel géographique officiel (région puis départements), indépendant des pharmacies déjà
     * publiées. Sert à proposer une région même avant qu'une pharmacie n'y soit publiée.
     *
     * @return list<array{region: string, departments: list<string>}>
     */
    public function regions(string $countryCode = ''): array
    {
        $code = $countryCode !== '' ? $countryCode : (string) ($this->db->one("SELECT code FROM countries WHERE status = 'active' ORDER BY code LIMIT 1")['code'] ?? '');
        if ($code === '') {
            return [];
        }
        $row = $this->db->one('SELECT config_value FROM country_configs WHERE country_code = ? AND config_key = ?', [$code, 'geography']);
        if ($row === null) {
            return [];
        }
        $tree = json_decode((string) $row['config_value'], true) ?? [];
        $out = [];
        foreach ($tree as $region => $departments) {
            $out[] = ['region' => (string) $region, 'departments' => array_values((array) $departments)];
        }
        return $out;
    }

    /** @return array{0: float, 1: float}|null */
    private function position(string $lat, string $lng): ?array
    {
        if ($lat === '' && $lng === '') {
            return null;
        }
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            throw new ApiException('validation_failed', 422, ['fields' => ['lat' => 'position']]);
        }
        return [(float) $lat, (float) $lng];
    }

    /** @return list<float> */
    private function box(string $bbox): array
    {
        $parts = explode(',', $bbox);
        if (count($parts) !== 4 || count(array_filter($parts, 'is_numeric')) !== 4) {
            throw new ApiException('validation_failed', 422, ['fields' => ['bbox' => 'format']]);
        }
        return array_map('floatval', $parts);
    }

    /** Centre des pharmacies publiées d'un quartier. @return array{0: float, 1: float}|null */
    private function districtCentre(string $district, string $city): ?array
    {
        $points = [];
        $rows = $this->db->all('SELECT city, district, latitude, longitude FROM public_pharmacies WHERE visible = ? AND latitude IS NOT NULL AND longitude IS NOT NULL', [1]);
        foreach ($rows as $r) {
            if (mb_strtolower((string) $r['district']) === mb_strtolower($district) && ($city === '' || $r['city'] === $city)) {
                $points[] = [(float) $r['latitude'], (float) $r['longitude']];
            }
        }
        if ($points === []) {
            return null;
        }
        return [array_sum(array_column($points, 0)) / count($points), array_sum(array_column($points, 1)) / count($points)];
    }

    /** Distance à vol d'oiseau (haversine). @param array{0: float, 1: float} $a @param array{0: float, 1: float} $b */
    private function metres(array $a, array $b): int
    {
        $lat = deg2rad($b[0] - $a[0]);
        $lng = deg2rad($b[1] - $a[1]);
        $h = sin($lat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($lng / 2) ** 2;
        return (int) round(2 * 6371000 * asin(min(1.0, sqrt($h))));
    }
}
