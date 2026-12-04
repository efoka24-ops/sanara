<?php
declare(strict_types=1);

namespace Sanara\Modules\Http;

use Sanara\Common\Auth\AuthService;
use Sanara\Common\Auth\JwtService;
use Sanara\Common\Auth\PasswordHasher;
use Sanara\Common\Auth\RefreshTokenService;
use Sanara\Common\Clock;
use Sanara\Common\Config;
use Sanara\Common\Jobs\JobQueue;
use Sanara\Common\Persistence\Db;
use Sanara\Common\Persistence\UserRepository;
use Sanara\Common\RateLimit\RateLimiter;
use Sanara\Common\Rbac\Authorizer;
use Sanara\Common\Storage\EncryptedStorage;
use Sanara\Common\Tenancy\TenantContext;
use Sanara\Modules\Applications\ActivationService;
use Sanara\Modules\Applications\ApplicationService;
use Sanara\Modules\Applications\PublicPharmacyService;
use Sanara\Modules\Applications\ReviewService;
use Sanara\Modules\Notifications\Email\EmailTemplates;
use Sanara\Modules\Notifications\Email\LogMailer;
use Sanara\Modules\Notifications\Email\SmtpMailer;
use Sanara\Modules\Notifications\MailJobHandler;
use Sanara\Modules\Security\CaptchaVerifier;
use Sanara\Modules\Stock\StockService;

/** Composition des services d'une requête. Les tests la construisent avec une base SQLite et une horloge figée. */
final class Services
{
    public readonly JwtService $jwt;
    public readonly AuthService $auth;
    public readonly Authorizer $authz;
    public readonly RateLimiter $limiter;
    public readonly JobQueue $jobs;
    public readonly \Sanara\Common\PlatformSettings $platform;
    public readonly \Sanara\Modules\Admin\SubscriptionPolicy $subscriptions;
    public readonly EncryptedStorage $storage;
    public readonly ApplicationService $applications;
    public readonly ReviewService $review;
    public readonly ActivationService $activation;
    public readonly TenantContext $tenant;
    public readonly MailJobHandler $mail;
    public readonly \Sanara\Common\Audit\AuditLogger $audit;
    public readonly \Sanara\Modules\Tenants\TenantSetupService $setup;
    public readonly \Sanara\Modules\Tenants\StorefrontService $storefront;
    public readonly \Sanara\Modules\Requests\PatientService $patients;
    public readonly \Sanara\Modules\Requests\ProcessingService $requests;
    public readonly \Sanara\Modules\Requests\PresenceService $presence;
    public readonly \Sanara\Modules\Tenants\DashboardService $dashboard;
    public readonly \Sanara\Modules\Requests\EscalationService $escalation;
    public readonly \Sanara\Modules\Notifications\Sms\SmsProvider $sms;
    public readonly \Sanara\Modules\Notifications\Sms\LocalOtpProvider $otp;
    public readonly \Sanara\Modules\Notifications\Sms\SmsTemplates $smsTexts;
    public readonly \Sanara\Modules\Team\TeamService $team;
    public readonly \Sanara\Modules\Applications\ActivationResendService $activationResend;
    public readonly \Sanara\Modules\Catalog\CatalogService $catalog;
    public readonly \Sanara\Modules\Catalog\CatalogTransfer $catalogTransfer;
    public readonly \Sanara\Modules\Catalog\ReferenceCatalog $reference;
    public readonly StockService $stock;
    public readonly \Sanara\Modules\Purchases\PurchaseService $purchases;
    public readonly \Sanara\Modules\Reports\ReportService $reports;
    /** US17 : dossiers patients de l'officine (à ne pas confondre avec les demandes du site public). */
    public readonly \Sanara\Modules\Patients\PatientService $patientRecords;
    public readonly \Sanara\Modules\Finance\FinanceService $finance;
    public readonly \Sanara\Modules\Notifications\NotificationService $notifications;
    public readonly \Sanara\Modules\Tenants\DataService $data;
    public readonly \Sanara\Modules\Stock\TransferService $transfers;
    public readonly \Sanara\Modules\Requests\PharmacyReviewService $reviews;
    public readonly \Sanara\Modules\Requests\AutonomyService $autonomy;
    public readonly \Sanara\Modules\Stock\InventoryService $inventory;
    public readonly \Sanara\Modules\Sales\SalesService $sales;
    public readonly \Sanara\Modules\Sales\CashService $cash;
    public readonly \Sanara\Modules\Sales\ReturnsService $returns;
    public readonly EmailTemplates $templates;
    public readonly \Sanara\Modules\Admin\AdminService $admin;
    public readonly \Sanara\Modules\Security\MfaService $mfa;
    public readonly \Sanara\Modules\Security\PasswordResetService $passwordReset;
    public readonly \Sanara\Modules\Security\SessionService $sessions;
    public readonly \Sanara\Modules\Security\PinService $pin;
    public readonly \Sanara\Modules\Security\StationService $stations;
    public readonly \Sanara\Modules\Security\DeviceTrustService $trustedDevices;
    public readonly \Sanara\Modules\Security\SmsMfaService $smsMfa;
    public readonly PublicPharmacyService $publicPharmacies;
    public readonly \Sanara\Modules\Applications\PublicPharmacyProjection $publicProjection;
    public readonly CaptchaVerifier $captcha;
    public readonly \Sanara\Modules\Sync\SyncService $sync;
    public readonly \Sanara\Modules\Sync\DeviceService $devices;
    public readonly \Sanara\Modules\Customers\CustomerService $customers;

    public function __construct(public readonly Db $db, public readonly Clock $clock, public readonly Config $config, ?EncryptedStorage $storage = null, ?\Sanara\Modules\Notifications\Sms\SmsProvider $sms = null)
    {
        $users = new UserRepository($db, $clock);
        $hasher = new PasswordHasher();
        $this->jwt = new JwtService($config->jwtSecret, $clock);
        $this->authz = new Authorizer($db);
        $this->limiter = new RateLimiter($db, $clock);
        $this->jobs = new JobQueue($db, $clock);
        $this->platform = new \Sanara\Common\PlatformSettings($db);
        // Sans fournisseur configuré, les SMS sont seulement journalisés (aucune clé dans le dépôt).
        $this->sms = $sms ?? ($config->smsUrl !== '' && $config->smsKey !== ''
            ? new \Sanara\Modules\Notifications\Sms\TeeeotpSmsProvider($config->smsUrl, $config->smsKey)
            : new \Sanara\Modules\Notifications\Sms\ConsoleSmsProvider());
        // Codes de vérification générés par Sanara, envoyés par SMS (service configuré) et par e-mail.
        $this->smsTexts = new \Sanara\Modules\Notifications\Sms\SmsTemplates($db);
        $this->otp = new \Sanara\Modules\Notifications\Sms\LocalOtpProvider($db, $clock, $this->sms, $config->env === 'testing', $this->jobs, $this->smsTexts);

        $this->subscriptions = new \Sanara\Modules\Admin\SubscriptionPolicy($db, $clock, $this->jobs);
        $key = base64_decode($config->storageKey, true);
        $box = new \Sanara\Common\Crypto\SecretBox($key !== false && strlen($key) === 32 ? $key : sodium_crypto_generichash('sanara-mfa|' . $config->jwtSecret));
        $this->mfa = new \Sanara\Modules\Security\MfaService($db, $clock, $box, 'Sanara');
        $this->trustedDevices = new \Sanara\Modules\Security\DeviceTrustService($db, $clock);
        $this->auth = new AuthService($users, $hasher, $this->jwt, new RefreshTokenService($db, $clock), $clock, $this->mfa, fn (): bool => $config->enforceAdminMfa && $this->platform->on('admin_mfa'), function (array $u) use ($db): void {
            // Prévient le titulaire de la pharmacie (ou l'intéressé s'il n'y en a pas) qu'un compte vient d'être verrouillé.
            $to = $u['tenant_id'] !== null
                ? array_column($db->all("SELECT email FROM users WHERE tenant_id = ? AND role_code = 'owner' AND status = 'active'", [$u['tenant_id']]), 'email')
                : [];
            foreach ($to !== [] ? $to : [$u['email']] as $email) {
                $this->jobs->push('mail', ['template' => 'account_locked', 'to' => $email, 'locale' => 'fr', 'vars' => ['compte' => $u['email']]]);
            }
        }, $this->trustedDevices, $this->otp, fn (): bool => $this->platform->on('new_device_code'));
        $this->smsMfa = new \Sanara\Modules\Security\SmsMfaService($db, $clock, $this->otp, $hasher);
        $this->passwordReset = new \Sanara\Modules\Security\PasswordResetService($db, $clock, $hasher, $this->jobs, $config->appUrl);
        $this->sessions = new \Sanara\Modules\Security\SessionService($db, $clock);
        $this->pin = new \Sanara\Modules\Security\PinService($db, $hasher);
        $this->stations = new \Sanara\Modules\Security\StationService($db, $clock, $this->pin, $this->auth);
        $this->captcha = new CaptchaVerifier($config->captchaEnabled);
        $this->tenant = new TenantContext();
        $this->storage = $storage ?? new EncryptedStorage(
            $config->storageDir !== '' ? $config->storageDir : dirname(__DIR__, 4) . '/storage-private',
            (string) base64_decode($config->storageKey, true),
            hash_hmac('sha256', 'storage-url', $config->jwtSecret),
        );
        $this->applications = new ApplicationService($db, $clock, $this->storage, $this->jobs);
        $this->publicPharmacies = new PublicPharmacyService($db, $clock, $this->storage);
        $this->publicProjection = new \Sanara\Modules\Applications\PublicPharmacyProjection($db, $clock, $this->subscriptions);
        $this->review = new ReviewService($db, $clock, $this->jobs, $config->appUrl, $this->platform, $this->subscriptions);
        $this->activation = new ActivationService($db, $clock, $hasher, $this->otp);
        $mailer = match (true) {
            $config->mailDir !== '' && $config->env !== 'production' => new \Sanara\Modules\Notifications\Email\FileMailer($config->mailDir),
            $config->mailHost !== '' => new SmtpMailer($config->mailHost, $config->mailPort, $config->mailEncryption, $config->mailUser, $config->mailPassword, $config->mailFromName),
            default => new LogMailer(),
        };
        $this->templates = new EmailTemplates($db);
        $this->mail = new MailJobHandler($this->jobs, $mailer, $this->templates);
        $this->admin = new \Sanara\Modules\Admin\AdminService($db, $clock, $this->templates, $this->subscriptions);
        $this->activationResend = new \Sanara\Modules\Applications\ActivationResendService($db, $clock, $this->activation, $this->jobs, $config->appUrl, $this->platform);
        $this->audit = new \Sanara\Common\Audit\AuditLogger($db, $clock);
        $tdb = new \Sanara\Common\Tenancy\TenantDb($db, $this->tenant, new \Sanara\Common\Tenancy\ChangeLog($db, $clock));
        $this->setup = new \Sanara\Modules\Tenants\TenantSetupService($db, $tdb, $this->tenant, $clock);
        $this->storefront = new \Sanara\Modules\Tenants\StorefrontService($db, $tdb, $this->tenant, $clock, $this->storage);
        $this->catalog = new \Sanara\Modules\Catalog\CatalogService($db, $tdb, $clock);
        $this->catalogTransfer = new \Sanara\Modules\Catalog\CatalogTransfer($this->catalog);
        $this->reference = new \Sanara\Modules\Catalog\ReferenceCatalog($db, $this->catalog);
        $this->stock = new StockService($db, $tdb, $clock, $this->tenant);
        $this->notifications = new \Sanara\Modules\Notifications\NotificationService($db, $clock, $this->authz);
        $this->reviews = new \Sanara\Modules\Requests\PharmacyReviewService($db, $clock);
        $this->transfers = new \Sanara\Modules\Stock\TransferService($db, $tdb, $this->tenant, $clock, $this->stock, $this->catalog);
        $this->data = new \Sanara\Modules\Tenants\DataService($db, $this->tenant, $clock, $this->storage);
        $this->purchases = new \Sanara\Modules\Purchases\PurchaseService($db, $tdb, $this->tenant, $clock, $this->stock, $this->jobs, $this->notifications);
        $this->finance = new \Sanara\Modules\Finance\FinanceService($db, $tdb, $this->tenant, $clock);
        $this->reports = new \Sanara\Modules\Reports\ReportService($db, $this->tenant, $clock, $this->stock, $this->jobs, $this->notifications);
        $this->inventory = new \Sanara\Modules\Stock\InventoryService($db, $tdb, $clock);
        $seq = new \Sanara\Modules\Sales\Sequences($db, $tdb);
        $this->cash = new \Sanara\Modules\Sales\CashService($db, $tdb, $clock, $seq);
        $this->customers = new \Sanara\Modules\Customers\CustomerService($db, $tdb, $clock, $this->cash, $seq, $this->tenant);
        $ledger = new \Sanara\Modules\Requests\RequestLedger($db, $tdb, $clock, $this->platform);
        $this->patientRecords = new \Sanara\Modules\Patients\PatientService($db, $tdb, $this->tenant, $clock, $this->storage);
        $this->sales = new \Sanara\Modules\Sales\SalesService($db, $tdb, $clock, $this->stock, $this->cash, $seq, $this->authz, $this->pin, $this->tenant, $this->customers, $ledger, $this->patientRecords);
        $this->presence = new \Sanara\Modules\Requests\PresenceService($db, $tdb, $this->tenant, $clock);
        $this->dashboard = new \Sanara\Modules\Tenants\DashboardService($db, $tdb, $this->tenant, $clock, $this->authz, $this->cash, $this->stock, $this->presence);
        $this->escalation = new \Sanara\Modules\Requests\EscalationService($db, $tdb, $this->tenant, $clock, $this->jobs, $this->sms, $ledger, $this->smsTexts);
        $this->requests = new \Sanara\Modules\Requests\ProcessingService($db, $tdb, $clock, $this->storage, $this->stock, $ledger, $this->escalation, $this->tenant, $this->sms, $this->smsTexts);
        $this->autonomy = new \Sanara\Modules\Requests\AutonomyService($db, $tdb, $clock, $this->tenant, $this->requests, $this->stock, $ledger);
        $this->patients = new \Sanara\Modules\Requests\PatientService($db, $tdb, $this->tenant, $clock, $this->storage, $this->jobs, $seq, $ledger, $this->publicPharmacies, $this->presence, $this->escalation, $this->sms, $this->smsTexts);
        $this->returns = new \Sanara\Modules\Sales\ReturnsService($db, $tdb, $clock, $this->sales, $this->cash, $seq, $this->authz, $this->pin, $this->tenant, $this->customers);
        $this->devices = new \Sanara\Modules\Sync\DeviceService($db, $tdb, $clock, $this->audit, $this->tenant);
        $this->sync = new \Sanara\Modules\Sync\SyncService($db, $tdb, $clock, $this->sales, $this->cash, $this->authz, $this->audit, $this->tenant);
        $this->team = new \Sanara\Modules\Team\TeamService($db, $clock, $users, $this->authz, $this->activation, new RefreshTokenService($db, $clock), $this->jobs, $config->appUrl);
    }

    /** Contrôles quotidiens (péremptions, ruptures) de chaque pharmacie active ; sans effet répété grâce aux clés de dédoublonnage. */
    public function runDaily(): int
    {
        // Abonnements : relances, et retrait du site public des pharmacies passées en lecture seule.
        $n = $this->subscriptions->remind();
        $this->publicProjection->refreshAll();
        foreach ($this->db->all("SELECT id FROM tenants WHERE status = 'active'") as $t) {
            $this->tenant->set((string) $t['id']);
            try {
                $r = $this->stock->runDailyChecks();
                $n += $r['expiry_alerts'] + $r['stock_alerts'] + $r['expired_blocked'];
                if ($r['expiry_alerts'] + $r['stock_alerts'] > 0) {
                    $this->notifications->notify((string) $t['id'], 'stock_alert', 'Nouvelles alertes de stock', ($r['stock_alerts'] + $r['expiry_alerts']) . ' produit(s) à surveiller : ruptures, stock bas ou péremption proche.', '/app/stock');
                }
                // T223 : relance hebdomadaire des clients qui doivent de l'argent et l'ont accepté.
                $n += $this->customers->remindDebtors($this->sms, $this->jobs, (string) ($this->db->one('SELECT name FROM tenants WHERE id = ?', [$t['id']])['name'] ?? 'Votre pharmacie'), $this->smsTexts);
                // US35 (T266) : photos d'ordonnance effacées après la durée de conservation.
                $n += $this->data->purgeRequestDocuments();
                // US16 : rappel des échéances fournisseurs proches.
                $n += $this->purchases->remindDebts();
                // US30 : rapport de la semaine envoyé au titulaire le lundi.
                $n += $this->reports->sendWeekly();
            } finally {
                $this->tenant->clear();
            }
        }
        return $n;
    }
}
