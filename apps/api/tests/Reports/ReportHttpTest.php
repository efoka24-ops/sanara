<?php
declare(strict_types=1);

namespace Sanara\Tests\Reports;

use PHPUnit\Framework\TestCase;
use Sanara\Bootstrap;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Config;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Modules\Http\Services;
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/** US30 (T240 à T245) : rapports de ventes, marge, restriction des caissiers, stock, exports, rapport hebdomadaire. */
final class ReportHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    private Clock $clock;
    private Services $s;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        // Lundi 7 décembre 2026, 10 h à Douala.
        $this->clock = Clock::fixed('2026-12-07T09:00:00Z');
        $users = new UserRepository($this->db, $this->clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner' => 'Dr Ngo', 'cashier' => 'Paul', 'pharmacist' => 'Dr Ekane', 'accountant' => null] as $role => $name) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role, 'tenant_id' => 'T1', 'password_hash' => $hash, 'display_name' => $name]);
        }
        $this->db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        $this->s = new Services($this->db, $this->clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/rp-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $this->s);
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: string} */
    private function call(string $method, string $path, ?array $json = null, string $user = 'owner'): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.15.' . random_int(1, 250)]);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $r = $r->withQueryParams($query);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if (!isset($this->tokens[$user])) {
            $login = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.15.1'])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
            $this->tokens[$user] = (string) json_decode((string) $this->app->handle($login)->getBody(), true)['access'];
        }
        $res = $this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        $body = (string) $res->getBody();
        return [$res->getStatusCode(), json_decode($body, true) ?? [], $body];
    }

    private function product(string $name, int $price, int $cost, int $qty): string
    {
        $id = $this->call('POST', '/app/products', ['name' => $name, 'regulatory_status' => 'free', 'sale_price' => $price, 'purchase_price' => $cost, 'vat_bp' => 0])[1]['id'];
        if ($qty > 0) {
            $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => "L-$name", 'expiry' => '2029-01-01', 'quantity' => $qty, 'unit_cost' => $cost]);
        }
        return $id;
    }

    private function sell(string $user, string $product, int $qty, int $amount): void
    {
        $this->assertSame(201, $this->call('POST', '/app/sales', ['lines' => [['product_id' => $product, 'qty' => $qty]], 'payments' => [['method' => 'cash', 'amount' => $amount]]], $user)[0]);
    }

    public function testSalesAreGroupedWithTheirMarginAndMatchTheTills(): void
    {
        $para = $this->product('Paracétamol', 1000, 600, 20);
        $vit = $this->product('Vitamine C', 500, 300, 20);
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->call('POST', '/app/cash/open', ['station' => 'C2', 'opening_float' => 0], 'owner');
        $this->sell('cashier', $para, 3, 3000);
        $this->sell('cashier', $vit, 2, 1000);
        $this->sell('owner', $para, 1, 1000);

        [$st, $r] = $this->call('GET', '/app/reports/sales?from=2026-12-07&to=2026-12-07&group=product');
        $this->assertSame(200, $st);
        $rows = array_map(static fn ($x) => [$x['label'], $x['qty'], $x['revenue'], $x['cost'], $x['margin'], $x['margin_bp']], $r['rows']);
        $this->assertSame([['Paracétamol', 4, 4000, 2400, 1600, 4000], ['Vitamine C', 2, 1000, 600, 400, 4000]], $rows, 'marge au coût des lots sortis');
        $this->assertSame(['tickets' => 3, 'revenue' => 5000, 'margin' => 2000], array_intersect_key($r['totals'], ['tickets' => 1, 'revenue' => 1, 'margin' => 1]));
        $till = (int) $this->db->one("SELECT SUM(total) AS t FROM sales WHERE status <> 'cancelled'")['t'];
        $this->assertSame($till, $r['totals']['revenue'], 'concordant avec les ventes des caisses');

        $sellers = array_column($this->call('GET', '/app/reports/sales?from=2026-12-07&to=2026-12-07&group=seller')[1]['rows'], 'revenue', 'label');
        $this->assertSame(['Paul' => 4000, 'Dr Ngo' => 1000], $sellers);
        $this->assertSame(['Sans famille'], array_column($this->call('GET', '/app/reports/sales?from=2026-12-07&to=2026-12-07&group=family')[1]['rows'], 'label'));
        $this->assertSame([], $this->call('GET', '/app/reports/sales?from=2026-12-08&to=2026-12-08&group=day')[1]['rows']);
    }

    public function testACashierOnlySeesTheirOwnSales(): void
    {
        $para = $this->product('Paracétamol', 1000, 600, 20);
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->call('POST', '/app/cash/open', ['station' => 'C2', 'opening_float' => 0], 'owner');
        $this->sell('cashier', $para, 1, 1000);
        $this->sell('owner', $para, 5, 5000);
        $r = $this->call('GET', '/app/reports/sales?from=2026-12-07&to=2026-12-07&group=day', null, 'cashier')[1];
        $this->assertSame(1000, $r['totals']['revenue']);
        $this->assertSame(403, $this->call('GET', '/app/reports/stock', null, 'cashier')[0]);
        $this->assertSame(6000, $this->call('GET', '/app/reports/sales?from=2026-12-07&to=2026-12-07&group=day', null, 'accountant')[1]['totals']['revenue']);
    }

    public function testExportsForExcelAndPrinting(): void
    {
        $para = $this->product('Paracétamol', 1000, 600, 20);
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->sell('cashier', $para, 2, 2000);
        [$st, , $csv] = $this->call('GET', '/app/reports/sales?from=2026-12-01&to=2026-12-07&group=day&format=csv');
        $this->assertSame(200, $st);
        $this->assertStringContainsString("2026-12-07;1;2;2000;2000;1200;800;40,0", $csv);
        $this->assertStringContainsString('TOTAL;1;2;2000', $csv);
        [, , $html] = $this->call('GET', '/app/reports/sales?from=2026-12-01&to=2026-12-07&group=day&format=html');
        $this->assertStringContainsString('Ventes par jour', $html);
        $this->assertStringContainsString('Pharmacie T1', $html);
    }

    public function testStockRotationDormantProductsAndForecast(): void
    {
        $para = $this->product('Paracétamol', 1000, 600, 20);
        $this->product('Sirop ancien', 800, 400, 10);
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->sell('cashier', $para, 10, 10000);
        [$st, $r] = $this->call('GET', '/app/reports/stock');
        $this->assertSame(200, $st);
        $this->assertSame(10 * 600 + 10 * 400, $r['value']);
        $this->assertSame([['Sirop ancien', 10, 4000]], array_map(static fn ($d) => [$d['name'], $d['stock'], $d['value']], $r['dormant']));
        $first = $r['rotation'][0];
        $this->assertSame(['Paracétamol', 10, 30, 10], [$first['name'], $first['sold_30d'], $first['cover_days'], $first['forecast_30d']], '10 en stock au rythme de 10 par mois : 30 jours');
    }

    public function testTheWeeklyReportIsMailedOnMondayOnce(): void
    {
        $para = $this->product('Paracétamol', 1000, 600, 20);
        $this->clock->advance('-2 days');
        $this->tokens = [];
        $this->call('POST', '/app/cash/open', ['station' => 'C1', 'opening_float' => 0], 'cashier');
        $this->sell('cashier', $para, 2, 2000);
        $this->clock->advance('+2 days');
        $this->s->tenant->set('T1');
        $this->assertSame(1, $this->s->reports->sendWeekly());
        $this->assertSame(0, $this->s->reports->sendWeekly(), 'une fois par semaine');
        $mail = json_decode((string) $this->db->one("SELECT payload FROM jobs WHERE payload LIKE '%weekly_report%'")['payload'], true);
        $this->assertSame(['owner@t.cm', '2026-11-30', '2026-12-06'], [$mail['to'], $mail['vars']['du'], $mail['vars']['au']]);
        $this->assertStringContainsString('2', $mail['vars']['ca']);
        $this->clock->advance('+1 day');
        $this->assertSame(0, $this->s->reports->sendWeekly(), 'seulement le lundi');
    }
}
