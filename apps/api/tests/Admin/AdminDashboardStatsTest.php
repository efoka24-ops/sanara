<?php
declare(strict_types=1);

namespace Sanara\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Sanara\Common\Clock;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\Seeder;
use Sanara\Common\Ulid;
use Sanara\Modules\Admin\AdminService;
use Sanara\Modules\Notifications\Email\EmailTemplates;
use Sanara\Tests\Support\TestDb;

/** T257, T194, maquette S1 : demandes patients du mois, abonnements à renouveler, urgences et délai de prise en charge. */
final class AdminDashboardStatsTest extends TestCase
{
    private Db $db;
    private AdminService $admin;

    protected function setUp(): void
    {
        $this->db = TestDb::create();
        Seeder::roles($this->db);
        Seeder::cameroon($this->db);
        Seeder::platformDefaults($this->db);
        $clock = Clock::fixed('2026-11-27T09:00:00Z');
        $this->admin = new AdminService($this->db, $clock, new EmailTemplates($this->db));
    }

    private function request(string $tenant, string $created, bool $urgent, ?string $takenAfter = null, ?string $escalation = null): void
    {
        $id = Ulid::generate();
        $row = ['id' => $id, 'tenant_id' => $tenant, 'code' => strtoupper(bin2hex(random_bytes(20))), 'number' => 'SAN-' . random_int(10000, 99999), 'first_name' => 'X', 'phone' => '1', 'status' => $takenAfter ? 'processing' : 'received', 'urgent' => $urgent ? 1 : 0, 'locale' => 'fr', 'consent_version' => '1', 'consent_at' => $created, 'consent_ip_hash' => str_repeat('0', 64), 'created_at' => $created, 'updated_at' => $created, 'escalation_state' => $escalation];
        $this->db->insert('patient_requests', $row);
        if ($takenAfter !== null) {
            $taken = (new \DateTimeImmutable($created, new \DateTimeZone('UTC')))->modify($takenAfter)->format('Y-m-d H:i:s.v');
            $this->db->insert('request_events', ['id' => Ulid::generate(), 'tenant_id' => $tenant, 'request_id' => $id, 'kind' => 'taken', 'seq' => 2, 'created_at' => $taken]);
        }
    }

    private function plan(): string
    {
        return (string) $this->db->one("SELECT id FROM plans WHERE code = 'standard'")['id'];
    }

    public function testTheConsoleShowsTheMonthAtAGlance(): void
    {
        $this->request('T1', '2026-11-03 10:00:00.000', false);
        $this->request('T1', '2026-11-20 10:00:00.000', true, '+4 minutes', 'handled');
        $this->request('T2', '2026-11-25 10:00:00.000', true, '+10 minutes', 'handled');
        $this->request('T2', '2026-11-26 22:00:00.000', true, null, 'exhausted');
        $this->request('T1', '2026-10-30 10:00:00.000', true, '+60 minutes', 'handled');

        $this->db->insert('subscriptions', ['id' => Ulid::generate(), 'pharmacy_id' => 'T1', 'plan_id' => $this->plan(), 'status' => 'trial', 'stations' => 1, 'trial_ends_at' => '2026-12-05 00:00:00.000', 'created_at' => '2026-11-05 00:00:00.000', 'updated_at' => '2026-11-05 00:00:00.000']);
        $this->db->insert('subscriptions', ['id' => Ulid::generate(), 'pharmacy_id' => 'T2', 'plan_id' => $this->plan(), 'status' => 'active', 'stations' => 1, 'period_end' => '2027-02-01 00:00:00.000', 'created_at' => '2026-11-05 00:00:00.000', 'updated_at' => '2026-11-05 00:00:00.000']);

        $d = $this->admin->dashboard();
        $this->assertSame(4, $d['patient_requests_month'], 'novembre seulement');
        $this->assertSame(1, $d['renewals_due'], 'échéance dans les 14 jours');
        $this->assertSame(['urgent' => 3, 'handled' => 2, 'unanswered' => 1, 'average_minutes' => 7], $d['urgencies']);
    }
}
