<?php
declare(strict_types=1);

namespace Sanara\Tests\Applications;

use PHPUnit\Framework\TestCase;
use Sanara\Bootstrap;
use Sanara\Common\Clock;
use Sanara\Common\Config;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Modules\Http\Services;
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** T147 : référentiel géographique officiel du pays, indépendant des pharmacies publiées. */
final class GeographyReferenceHttpTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $db = TestDb::create();
        Seeder::roles($db);
        Seeder::cameroon($db);
        $s = new Services($db, Clock::fixed('2026-11-27T09:00:00Z'), Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/sa-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function get(string $path): array
    {
        $res = $this->app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    public function testTheOfficialListCoversAllRegionsEvenWithoutAnyPublishedPharmacy(): void
    {
        [$status, $body] = $this->get('/public/geo/regions');
        $this->assertSame(200, $status);
        $this->assertCount(10, $body['items']);
        $nord = array_values(array_filter($body['items'], static fn (array $r) => $r['region'] === 'Nord'))[0];
        $this->assertSame(['Bénoué', 'Faro', 'Mayo-Louti', 'Mayo-Rey'], $nord['departments']);
    }

    public function testAnUnknownCountryHasNoReference(): void
    {
        $this->assertSame([], $this->get('/public/geo/regions?country=ZZ')[1]['items']);
    }
}
