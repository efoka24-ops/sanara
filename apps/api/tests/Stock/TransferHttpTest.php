<?php
declare(strict_types=1);

namespace Sanara\Tests\Stock;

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

/** US9 (T216 à T219) : casse motivée et valorisée, transfert en transit, accusé de réception, droits. */
final class TransferHttpTest extends TestCase
{
    private const PW = 'Motdepasse#2026';
    private App $app;
    private Db $db;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        $clock = Clock::fixed('2026-12-03T09:00:00Z');
        $users = new UserRepository($this->db, $clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['keeper1' => ['storekeeper', 'T1'], 'cashier1' => ['cashier', 'T1'], 'keeper2' => ['storekeeper', 'T2'], 'owner1' => ['owner', 'T1']] as $name => [$role, $tenant]) {
            $users->create(['email' => "$name@t.cm", 'role_code' => $role, 'tenant_id' => $tenant, 'password_hash' => $hash]);
        }
        foreach (['T1' => 'Pharmacie Centre', 'T2' => 'Pharmacie Annexe'] as $t => $name) {
            $this->db->insert('tenants', ['id' => $t, 'country_code' => 'CM', 'name' => $name, 'slug' => strtolower($t), 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => "AG-$t", 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        }
        $s = new Services($this->db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/tr-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function call(string $method, string $path, ?array $json, string $user): array
    {
        $r = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '41.0.19.' . random_int(1, 250)]);
        if ($json !== null) {
            $r = $r->withHeader('Content-Type', 'application/json')->withBody((new StreamFactory())->createStream(json_encode($json)));
        }
        if (!isset($this->tokens[$user])) {
            $login = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.19.1'])
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['email' => "$user@t.cm", 'password' => self::PW])));
            $this->tokens[$user] = (string) json_decode((string) $this->app->handle($login)->getBody(), true)['access'];
        }
        $res = $this->app->handle($r->withHeader('Authorization', "Bearer {$this->tokens[$user]}"));
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true) ?? []];
    }

    /** @return array{0: string, 1: string} produit et lot chez T1 */
    private function stocked(): array
    {
        $id = $this->call('POST', '/app/products', ['name' => 'Amoxicilline 500', 'dci' => 'amoxicilline', 'regulatory_status' => 'prescription_only', 'sale_price' => 2800, 'purchase_price' => 1500, 'vat_bp' => 0], 'owner1')[1]['id'];
        $this->call('POST', '/app/stock/receipts', ['product_id' => $id, 'lot_number' => 'L2308A', 'expiry' => '2028-03-31', 'quantity' => 40, 'unit_cost' => 1500], 'keeper1');
        $lot = $this->call('GET', "/app/stock/products/$id/lots", null, 'keeper1')[1]['items'][0]['id'];
        return [$id, $lot];
    }

    private function available(string $user, string $name): int
    {
        return (int) (array_column($this->call('GET', '/app/stock/overview', null, $user)[1]['items'], 'available', 'name')[$name] ?? 0);
    }

    public function testABreakageWithAMotiveLowersTheStockAndIsValued(): void
    {
        [$id, $lot] = $this->stocked();
        [$st] = $this->call('POST', '/app/stock/adjustments', ['product_id' => $id, 'lot_id' => $lot, 'delta' => -2, 'reason' => 'Boîtes écrasées', 'kind' => 'breakage'], 'keeper1');
        $this->assertSame(201, $st);
        $this->assertSame(38, $this->available('keeper1', 'Amoxicilline 500'));
        $journal = $this->call('GET', '/app/stock/journal?from=2026-12-03&to=2026-12-03', null, 'keeper1')[1]['items'];
        $this->assertSame(['breakage', -2], [$journal[0]['kind'], $journal[0]['qty']]);
        $this->assertSame(403, $this->call('POST', '/app/stock/adjustments', ['product_id' => $id, 'lot_id' => $lot, 'delta' => -1, 'reason' => 'x', 'kind' => 'loss'], 'cashier1')[0], 'sans droit : refusé');
    }

    public function testATransferStaysInTransitUntilTheReceiverAcknowledgesIt(): void
    {
        [, $lot] = $this->stocked();
        [$st, $t] = $this->call('POST', '/app/stock/transfers', ['lot_id' => $lot, 'qty' => 10, 'note' => 'Dépannage annexe'], 'keeper1');
        $this->assertSame(201, $st);
        $this->assertSame(30, $this->available('keeper1', 'Amoxicilline 500'), 'sorti chez l’expéditeur');
        $this->assertSame(0, $this->available('keeper2', 'Amoxicilline 500'), 'en transit : pas encore chez le destinataire');
        $this->assertSame('in_transit', $this->call('GET', '/app/stock/transfers', null, 'keeper1')[1]['items'][0]['status']);

        $this->assertSame(404, $this->call('POST', '/app/stock/transfers/receive', ['code' => $t['code']], 'keeper1')[0], 'pas à soi-même');
        $this->assertSame(404, $this->call('POST', '/app/stock/transfers/receive', ['code' => 'TR-FAUX'], 'keeper2')[0]);
        [$st, $r] = $this->call('POST', '/app/stock/transfers/receive', ['code' => strtolower($t['code'])], 'keeper2');
        $this->assertSame(200, $st);
        $this->assertSame(['Amoxicilline 500', 'L2308A', 10], [$r['product'], $r['lot'], $r['qty']]);
        $this->assertSame(10, $this->available('keeper2', 'Amoxicilline 500'), 'produit créé chez le destinataire');
        $lots = $this->call('GET', "/app/stock/products/{$r['product_id']}/lots", null, 'keeper2')[1]['items'];
        $this->assertSame(['L2308A', '2028-03-31', 1500], [$lots[0]['lot_number'], $lots[0]['expiry'], $lots[0]['unit_cost']], 'même lot, même péremption, même coût');

        $sent = $this->call('GET', '/app/stock/transfers', null, 'keeper1')[1]['items'][0];
        $this->assertSame(['received', 'Pharmacie Annexe', 'out'], [$sent['status'], $sent['receiver'], $sent['direction']], 'accusé de réception visible chez l’expéditeur');
        $this->assertSame('in', $this->call('GET', '/app/stock/transfers', null, 'keeper2')[1]['items'][0]['direction']);
        $this->assertSame(404, $this->call('POST', '/app/stock/transfers/receive', ['code' => $t['code']], 'keeper2')[0], 'une seule réception');
    }

    public function testATransferInTransitCanBeCancelled(): void
    {
        [, $lot] = $this->stocked();
        $t = $this->call('POST', '/app/stock/transfers', ['lot_id' => $lot, 'qty' => 5], 'keeper1')[1];
        $this->assertSame(204, $this->call('POST', "/app/stock/transfers/{$t['id']}/cancel", [], 'keeper1')[0]);
        $this->assertSame(40, $this->available('keeper1', 'Amoxicilline 500'));
        $this->assertSame(404, $this->call('POST', '/app/stock/transfers/receive', ['code' => $t['code']], 'keeper2')[0]);
        $this->assertSame(409, $this->call('POST', "/app/stock/transfers/{$t['id']}/cancel", [], 'keeper1')[0]);
    }
}
