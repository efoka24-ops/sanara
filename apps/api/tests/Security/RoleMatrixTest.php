<?php
declare(strict_types=1);

namespace Sanara\Tests\Security;

use PHPUnit\Framework\TestCase;
use Sanara\Bootstrap;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Clock;
use Sanara\Common\Config;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Modules\Http\Services;
use Sanara\Tests\Support\TestDb;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * T316 : matrice rôle → écrans de l'atlas. Chaque écran est représenté par la lecture qui l'alimente ;
 * un rôle sans droit reçoit 403, jamais les données.
 */
final class RoleMatrixTest extends TestCase
{
    private const PW = 'Motdepasse#2026';

    /** Écran (maquette) => [lecture, rôles autorisés]. */
    private const MATRIX = [
        'H1 tableau de bord' => ['/app/dashboard', ['owner', 'pharmacist', 'storekeeper', 'preparateur', 'cashier', 'accountant']],
        'H2 demandes patients' => ['/app/requests', ['owner', 'pharmacist']],
        'H6 assistant' => ['/app/assistant/lexicon', ['owner', 'pharmacist']],
        'C1 catalogue' => ['/app/products', ['owner', 'pharmacist', 'storekeeper', 'preparateur', 'cashier']],
        'H5 stock' => ['/app/stock/overview', ['owner', 'pharmacist', 'storekeeper', 'preparateur']],
        'H4 caisse' => ['/app/cash/current', ['owner', 'pharmacist', 'preparateur', 'cashier']],
        'ventes et retours' => ['/app/sales', ['owner', 'pharmacist', 'preparateur', 'cashier']],
        'C3 crédit clients' => ['/app/customers', ['owner', 'pharmacist', 'preparateur', 'cashier', 'accountant']],
        'synchronisation' => ['/sync/conflicts', ['owner', 'pharmacist', 'storekeeper', 'preparateur']],
        'équipe et droits' => ['/app/team', ['owner']],
        'ma vitrine' => ['/app/storefront', ['owner']],
        'console super admin' => ['/admin/dashboard', ['super_admin']],
    ];

    private App $app;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $db = TestDb::create();
        Seeder::roles($db);
        Seeder::cameroon($db);
        Seeder::platformDefaults($db);
        $clock = Clock::fixed('2026-11-27T09:00:00Z');
        $users = new UserRepository($db, $clock);
        $hash = (new PasswordHasher())->hash(self::PW);
        foreach (['owner', 'pharmacist', 'storekeeper', 'preparateur', 'cashier', 'accountant'] as $role) {
            $users->create(['email' => "$role@t.cm", 'role_code' => $role, 'tenant_id' => 'T1', 'password_hash' => $hash]);
        }
        $users->create(['email' => 'super_admin@t.cm', 'role_code' => 'super_admin', 'password_hash' => $hash]);
        $db->insert('tenants', ['id' => 'T1', 'country_code' => 'CM', 'name' => 'Pharmacie T1', 'slug' => 't1', 'status' => 'active', 'public_visible' => 0, 'currency' => 'XAF', 'autonomy_level' => 1, 'license_number' => 'AG-T1', 'created_at' => '2026-01-01 00:00:00.000', 'updated_at' => '2026-01-01 00:00:00.000']);
        $s = new Services($db, $clock, Config::fromEnv(['APP_ENV' => 'testing', 'JWT_SECRET' => 'test-secret-with-at-least-32-characters!!']), new EncryptedStorage(sys_get_temp_dir() . '/sa-' . bin2hex(random_bytes(3)), random_bytes(32), 'url-secret-0123456789-0123456789-xx'));
        $this->app = Bootstrap::createApp(sys_get_temp_dir(), $s);
    }

    private function reach(string $role, string $path): int
    {
        if (!isset($this->tokens[$role])) {
            $r = (new ServerRequestFactory())->createServerRequest('POST', '/auth/login', ['REMOTE_ADDR' => '41.0.11.' . random_int(1, 250)])
                ->withParsedBody(['email' => "$role@t.cm", 'password' => self::PW]);
            $this->tokens[$role] = (string) (json_decode((string) $this->app->handle($r)->getBody(), true)['access'] ?? '');
        }
        $r = (new ServerRequestFactory())->createServerRequest('GET', $path, ['REMOTE_ADDR' => '41.0.11.' . random_int(1, 250)])
            ->withHeader('Authorization', 'Bearer ' . $this->tokens[$role]);
        return $this->app->handle($r)->getStatusCode();
    }

    public function testEachRoleReachesExactlyTheScreensOfItsJob(): void
    {
        $roles = ['owner', 'pharmacist', 'storekeeper', 'preparateur', 'cashier', 'accountant', 'super_admin'];
        $wrong = [];
        foreach (self::MATRIX as $screen => [$path, $allowed]) {
            foreach ($roles as $role) {
                $status = $this->reach($role, $path);
                $expected = in_array($role, $allowed, true);
                if ($expected !== ($status === 200) || (!$expected && !in_array($status, [401, 403], true))) {
                    $wrong[] = "$screen ($path) : $role reçoit $status";
                }
            }
        }
        $this->assertSame([], $wrong);
    }
}
