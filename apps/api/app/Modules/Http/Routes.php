<?php
declare(strict_types=1);

namespace Sanara\Modules\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Sanara\Common\Errors\ApiException;
use Sanara\Common\Rbac\RequirePermission;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

final class Routes
{
    /** Envoie les e-mails en attente après la réponse : filet de sécurité si le cron n'est pas encore configuré. */
    private static function drainLater(Services $s): void
    {
        if ($s->config->env === 'testing') {
            return;
        }
        register_shutdown_function(static function () use ($s): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                $s->mail->drain(3);
            } catch (\Throwable) {
            }
        });
    }

    public static function register(App $app, Services $s): void
    {
        $rf = $app->getResponseFactory();
        $json = static function (Response $res, mixed $data, int $status = 200): Response {
            $res->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            return $res->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($status);
        };
        $limit = static function (Request $req, string $bucket, int $max, int $window) use ($s): void {
            $ip = (string) ($req->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
            $r = $s->limiter->hit("$bucket:$ip", $max, $window);
            if (!$r['allowed']) {
                throw new ApiException('too_many_requests', 429, ['retryAfter' => $r['retryAfter']]);
            }
        };
        $body = static fn (Request $r): array => (array) ($r->getParsedBody() ?? []);

        // Déclencheur des tâches de fond pour le cron Camoo (URL appelée chaque minute) ; clé secrète obligatoire.
        $app->get('/internal/run-jobs', function (Request $req, Response $res) use ($s, $json) {
            $key = (string) ($req->getQueryParams()['key'] ?? '');
            if ($s->config->cronKey === '' || !hash_equals($s->config->cronKey, $key)) {
                throw new ApiException('forbidden', 403);
            }
            $daily = $s->limiter->hit('daily-stock', 1, 3600)['allowed'] ? $s->runDaily() : 0;
            $escalations = $s->escalation->run();
            return $json($res, ['mails_sent' => $s->mail->drain(20), 'daily_alerts' => $daily, 'escalations' => $escalations]);
        });

        // --- Authentification ---
        $app->post('/auth/login', function (Request $req, Response $res) use ($s, $json, $limit, $body) {
            $limit($req, 'login', $s->config->env === 'testing' ? 1000 : 10, 60);
            $b = $body($req);
            $r = $s->auth->login((string) ($b['email'] ?? ''), (string) ($b['password'] ?? ''), $b['device_id'] ?? null, $b['device_label'] ?? null, isset($b['device_token']) ? (string) $b['device_token'] : null);
            return $json($res, $r);
        });
        // T284, T073 : code reçu par SMS ou par e-mail après le mot de passe.
        $app->post('/auth/code/verify', function (Request $req, Response $res) use ($s, $json, $limit, $body) {
            $limit($req, 'code', $s->config->env === 'testing' ? 1000 : 10, 60);
            $b = $body($req);
            return $json($res, $s->auth->completeCode((string) ($b['code_token'] ?? ''), (string) ($b['code'] ?? ''), !empty($b['trust'])));
        });
        $app->post('/auth/code/resend', function (Request $req, Response $res) use ($s, $json, $limit, $body) {
            $limit($req, 'code-resend', $s->config->env === 'testing' ? 1000 : 5, 900);
            return $json($res, $s->auth->resendCode((string) ($body($req)['code_token'] ?? '')));
        });
        $app->post('/auth/refresh', function (Request $req, Response $res) use ($s, $json, $limit, $body) {
            $limit($req, 'refresh', 30, 60);
            return $json($res, $s->auth->refresh((string) ($body($req)['refresh'] ?? '')));
        });
        $app->post('/auth/logout', function (Request $req, Response $res) use ($s, $body) {
            $s->auth->logout((string) ($body($req)['refresh'] ?? ''));
            return $res->withStatus(204);
        });
        $app->get('/auth/me', function (Request $req, Response $res) use ($s, $json) {
            $id = (string) $req->getAttribute('userId');
            $setup = $req->getAttribute('scope') === 'setup';
            return $json($res, [
                'id' => $id, 'role' => $req->getAttribute('role'), 'tenant_id' => $req->getAttribute('tenantId'),
                'permissions' => $setup ? [] : $s->authz->permissionsFor($id), 'mfa_setup_required' => $setup, 'mfa_enabled' => $s->mfa->isEnabled($id), 'mfa_sms' => $s->smsMfa->isEnabled($id),
            ]);
        })->add(new AuthMiddleware($s->jwt, $s->tenant, true));

        // --- Double vérification (US5) ---
        $app->post('/auth/mfa/verify', function (Request $req, Response $res) use ($s, $json, $limit, $body) {
            $limit($req, 'mfa', $s->config->env === 'testing' ? 1000 : 10, 60);
            $b = $body($req);
            return $json($res, $s->auth->completeMfa((string) ($b['mfa_token'] ?? ''), (string) ($b['code'] ?? '')));
        });
        $app->group('/auth/mfa', function (RouteCollectorProxy $g) use ($s, $json, $body) {
            $g->post('/begin', fn (Request $q, Response $r) => $json($r, $s->mfa->begin((string) $q->getAttribute('userId'))));
            $g->post('/confirm', function (Request $q, Response $r) use ($s, $json, $body) {
                $codes = $s->mfa->confirm((string) $q->getAttribute('userId'), (string) ($body($q)['code'] ?? ''));
                $s->audit->record('mfa.enable', ['user_id' => (string) $q->getAttribute('userId'), 'tenant_id' => $q->getAttribute('tenantId')]);
                return $json($r, ['backup_codes' => $codes]);
            });
            $g->post('/disable', function (Request $q, Response $r) use ($s, $body) {
                $s->mfa->disable((string) $q->getAttribute('userId'), (string) ($body($q)['code'] ?? ''));
                $s->audit->record('mfa.disable', ['user_id' => (string) $q->getAttribute('userId'), 'tenant_id' => $q->getAttribute('tenantId')]);
                return $r->withStatus(204);
            });
        })->add(new AuthMiddleware($s->jwt, $s->tenant, true));

        // --- Mot de passe oublié ---
        $app->post('/auth/password/forgot', function (Request $req, Response $res) use ($s, $limit, $body) {
            $limit($req, 'forgot', 5, 3600);
            $s->passwordReset->request((string) ($body($req)['email'] ?? ''));
            self::drainLater($s);
            return $res->withStatus(204);
        });
        $app->get('/auth/password/reset/{token}', fn (Request $q, Response $r, array $a) => $json($r, ['usable' => $s->passwordReset->isUsable($a['token'])]));
        $app->post('/auth/password/reset/{token}', function (Request $req, Response $res, array $a) use ($s, $limit, $body) {
            $limit($req, 'reset', 10, 3600);
            $s->passwordReset->reset($a['token'], (string) ($body($req)['password'] ?? ''));
            return $res->withStatus(204);
        });

        // --- Sessions et PIN de l'utilisateur connecté ---
        $app->group('/auth', function (RouteCollectorProxy $g) use ($s, $json, $body, $limit) {
            $g->get('/sessions', fn (Request $q, Response $r) => $json($r, ['sessions' => $s->sessions->list((string) $q->getAttribute('userId'))]));
            $g->delete('/sessions/{family}', function (Request $q, Response $r, array $a) use ($s) {
                $s->sessions->revoke((string) $q->getAttribute('userId'), $a['family']);
                return $r->withStatus(204);
            });
            $g->post('/sessions/revoke-all', function (Request $q, Response $r) use ($s) {
                $s->sessions->revokeAll((string) $q->getAttribute('userId'));
                $s->trustedDevices->revokeAll((string) $q->getAttribute('userId'));
                return $r->withStatus(204);
            });
            // T284 : appareils de confiance.
            $g->get('/devices', fn (Request $q, Response $r) => $json($r, ['devices' => $s->trustedDevices->list((string) $q->getAttribute('userId'))]));
            $g->post('/devices/{id}/revoke', function (Request $q, Response $r, array $a) use ($s) {
                $s->trustedDevices->revoke((string) $q->getAttribute('userId'), $a['id']);
                return $r->withStatus(204);
            });
            // T073 : double vérification par SMS.
            $g->post('/mfa/sms/begin', function (Request $q, Response $r) use ($s, $json, $limit) {
                $limit($q, 'mfa-sms', 5, 900);
                return $json($r, $s->smsMfa->begin((string) $q->getAttribute('userId')));
            });
            $g->post('/mfa/sms/confirm', function (Request $q, Response $r) use ($s, $body) {
                $b = $body($q);
                $s->smsMfa->confirm((string) $q->getAttribute('userId'), (string) ($b['challenge'] ?? ''), (string) ($b['code'] ?? ''));
                return $r->withStatus(204);
            });
            $g->post('/mfa/sms/disable', function (Request $q, Response $r) use ($s, $body) {
                $s->smsMfa->disable((string) $q->getAttribute('userId'), (string) ($body($q)['password'] ?? ''));
                return $r->withStatus(204);
            });
            $g->put('/pin', function (Request $q, Response $r) use ($s, $body) {
                $s->pin->set((string) $q->getAttribute('userId'), (string) ($body($q)['pin'] ?? ''));
                return $r->withStatus(204);
            });
            $g->post('/pin/verify', function (Request $q, Response $r) use ($s, $json, $body, $limit) {
                $limit($q, 'pin', 30, 60);
                return $json($r, ['valid' => $s->pin->verify((string) $q->getAttribute('userId'), (string) ($body($q)['pin'] ?? ''))]);
            });
            // A7 : « Se souvenir de ce poste » ; le PIN de caisse suffira ensuite pour se connecter ici.
            $g->post('/station', function (Request $q, Response $r) use ($s, $json, $body) {
                $tenant = $q->getAttribute('tenantId');
                if ($tenant === null || $tenant === '') {
                    throw new \Sanara\Common\Errors\ApiException('forbidden', 403);
                }
                return $json($r, ['station_token' => $s->stations->remember((string) $tenant, (string) $q->getAttribute('userId'), (string) ($body($q)['label'] ?? ''))], 201);
            });
        })->add(new AuthMiddleware($s->jwt, $s->tenant));

        // --- Connexion par code PIN de caisse sur un poste reconnu (A7, T285) ---
        $app->post('/auth/station/staff', function (Request $req, Response $res) use ($s, $json, $body, $limit) {
            $limit($req, 'station-staff', 60, 60);
            return $json($res, $s->stations->staff((string) ($body($req)['station_token'] ?? '')));
        });
        $app->post('/auth/pin-login', function (Request $req, Response $res) use ($s, $json, $body, $limit) {
            $limit($req, 'pin-login', $s->config->env === 'testing' ? 1000 : 20, 60);
            $b = $body($req);
            return $json($res, $s->stations->login((string) ($b['station_token'] ?? ''), (string) ($b['user_id'] ?? ''), (string) ($b['pin'] ?? '')));
        });

        // --- Activation (US3) ---
        $app->get('/public/activation/{token}', function (Request $req, Response $res, array $a) use ($s, $json) {
            return $json($res, ['usable' => $s->activation->isUsable($a['token'])]);
        });
        $app->post('/public/activation/{token}', function (Request $req, Response $res, array $a) use ($s, $body, $limit, $json) {
            $limit($req, 'activate', 10, 3600);
            // A6 : un code par SMS et par e-mail est demandé avant l'activation.
            $step = $s->activation->start($a['token'], (string) ($body($req)['password'] ?? ''));
            return $step['code_required'] ? $json($res, $step) : $res->withStatus(204);
        });
        $app->post('/public/activation/{token}/code', function (Request $req, Response $res, array $a) use ($s, $body, $limit) {
            $limit($req, 'activate-code', 10, 900);
            $s->activation->confirm($a['token'], (string) ($body($req)['code'] ?? ''));
            return $res->withStatus(204);
        });
        $app->post('/public/activation/{token}/code/resend', function (Request $req, Response $res, array $a) use ($s, $limit) {
            $limit($req, 'activate-resend', 3, 900);
            $s->activation->resend($a['token']);
            return $res->withStatus(204);
        });

        $app->post('/public/activation-resend', function (Request $req, Response $res) use ($s, $limit, $body) {
            $limit($req, 'resend-activation', 5, 3600);
            $s->activationResend->resend((string) ($body($req)['email'] ?? ''));
            self::drainLater($s);
            return $res->withStatus(204); // même réponse que le compte existe ou non
        });

        // Réponses publiques revalidées à chaque fois : une réponse inchangée n'est pas renvoyée (réseaux lents),
        // et une pharmacie retirée disparaît aussitôt.
        $revalidated = static function (Request $req, Response $res, array $data) use ($json): Response {
            $res = $json($res, $data);
            $etag = '"' . hash('sha256', (string) $res->getBody()) . '"';
            $res = $res->withHeader('ETag', $etag)->withHeader('Cache-Control', 'public, no-cache');
            if (!str_contains($req->getHeaderLine('If-None-Match'), trim($etag, '"'))) {
                return $res;
            }
            return $res->withStatus(304)->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream(''));
        };
        $app->get('/public/pharmacies', fn (Request $req, Response $res) => $revalidated($req, $res, $s->publicPharmacies->search($req->getQueryParams())));
        $app->get('/public/pharmacies/{id}', function (Request $req, Response $res, array $a) use ($s, $revalidated) {
            $sheet = $s->publicPharmacies->find($a['id']);
            // US33 : avis publiés après modération.
            $tid = (string) ($s->db->one('SELECT tenant_id FROM public_pharmacies WHERE id = ?', [$a['id']])['tenant_id'] ?? '');
            return $revalidated($req, $res, $sheet + ['reviews' => $s->reviews->published($tid)]);
        });
        $app->get('/public/pharmacies/{id}/photos/{photo}', function (Request $req, Response $res, array $a) use ($s) {
            $p = $s->publicPharmacies->photo($a['id'], $a['photo']);
            $res->getBody()->write($p['bytes']);
            // Une photo ne change jamais sous le même identifiant.
            return $res->withHeader('Content-Type', $p['mime'])->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Cache-Control', 'public, max-age=604800, immutable');
        });
        $app->get('/public/status', fn (Request $req, Response $res) => $json($res, ['maintenance' => $s->platform->on('maintenance'), 'desktop_version' => $s->platform->get('desktop_version')]));
        $app->get('/public/insurances', fn (Request $req, Response $res) => $revalidated($req, $res, ['items' => $s->publicPharmacies->insurances()]));
        $app->get('/public/geo', fn (Request $req, Response $res) => $revalidated($req, $res, ['items' => $s->publicPharmacies->places()]));
        $app->get('/public/geo/regions', function (Request $req, Response $res) use ($s, $revalidated) {
            $country = (string) ($req->getQueryParams()['country'] ?? '');
            return $revalidated($req, $res, ['items' => $s->publicPharmacies->regions($country)]);
        });

        // --- Demandes patients (US21, US23, US26) : sans compte, protégées par le code de suivi ---
        $app->post('/public/pharmacies/{id}/requests', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $body) {
            // Les scénarios de bout en bout envoient tous depuis la machine locale : limite levée pour eux seuls.
            $local = $s->config->env === 'testing' && ($req->getServerParams()['REMOTE_ADDR'] ?? '') === '127.0.0.1';
            $limit($req, 'patient-request', $local ? 1000 : 5, 3600);
            // Une ordonnance est une donnée de santé : jamais en clair en production.
            if ($s->config->env === 'production' && $req->getUri()->getScheme() !== 'https' && ($req->getServerParams()['HTTPS'] ?? '') !== 'on') {
                throw new ApiException('https_required', 403);
            }
            $out = $s->patients->submit($a['id'], $body($req), (string) ($req->getServerParams()['REMOTE_ADDR'] ?? ''));
            self::drainLater($s);
            return $json($res, $out, 201);
        });
        $private = static fn (Response $res): Response => $res->withHeader('Cache-Control', 'private, no-store');
        $app->get('/public/requests/{code}', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $private) {
            $limit($req, 'patient-follow', 600, 3600);
            return $private($json($res, $s->patients->view($a['code'])));
        });
        $app->post('/public/requests/{code}/pages', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $body, $private) {
            $limit($req, 'patient-pages', 10, 3600);
            return $private($json($res, $s->patients->addPages($a['code'], $body($req))));
        });
        $app->post('/public/requests/{code}/decision', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $body, $private) {
            $limit($req, 'patient-action', 60, 3600);
            return $private($json($res, $s->patients->decide($a['code'], $body($req))));
        });
        $app->post('/public/requests/{code}/message', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $body, $private) {
            $limit($req, 'patient-action', 60, 3600);
            $out = $s->patients->message($a['code'], (string) ($body($req)['text'] ?? ''));
            self::drainLater($s);
            return $private($json($res, $out));
        });
        $app->post('/public/requests/{code}/review', function (Request $req, Response $res, array $a) use ($s, $limit, $body) {
            $limit($req, 'review', 10, 3600);
            $b = $body($req);
            $s->reviews->submit($a['code'], (int) ($b['rating'] ?? 0), isset($b['comment']) ? (string) $b['comment'] : null);
            return $res->withStatus(204);
        });
        $app->post('/public/requests/{code}/urgent', function (Request $req, Response $res, array $a) use ($s, $json, $limit, $private) {
            $limit($req, 'patient-urgent', 5, 3600);
            $out = $s->patients->urgent($a['code']);
            self::drainLater($s);
            return $private($json($res, $out));
        });

        // --- Demandes d'accès (US1) ---
        $docs = static function (Request $req): array {
            $out = [];
            foreach ((array) ($req->getParsedBody()['documents'] ?? []) as $type => $d) {
                $bytes = is_array($d) ? base64_decode((string) ($d['base64'] ?? ''), true) : false;
                if ($bytes !== false) {
                    $out[(string) $type] = ['name' => (string) ($d['name'] ?? 'document'), 'bytes' => $bytes];
                }
            }
            foreach ($req->getUploadedFiles() as $type => $f) {
                if ($f->getError() === UPLOAD_ERR_OK) {
                    $out[(string) str_replace('doc_', '', (string) $type)] = ['name' => (string) $f->getClientFilename(), 'bytes' => (string) $f->getStream()];
                }
            }
            return $out;
        };
        $app->post('/public/applications', function (Request $req, Response $res) use ($s, $json, $limit, $body, $docs) {
            $limit($req, 'application', 5, 3600);
            $b = $body($req);
            $s->captcha->verify(isset($b['captcha_token']) ? (string) $b['captcha_token'] : null);
            $out = $s->applications->submit($b, $docs($req));
            self::drainLater($s);
            return $json($res, $out, 201);
        });
        $app->get('/public/applications/{code}/status', function (Request $req, Response $res, array $a) use ($s, $json) {
            return $json($res, $s->applications->status($a['code']));
        });
        $app->post('/public/applications/{code}/documents', function (Request $req, Response $res, array $a) use ($s, $limit, $docs, $body) {
            $limit($req, 'resend', 10, 3600);
            $type = (string) ($body($req)['doc_type'] ?? '');
            $d = $docs($req)[$type] ?? throw new ApiException('validation_failed', 422);
            $s->applications->resendDocument($a['code'], $type, $d['name'], $d['bytes']);
            return $res->withStatus(204);
        });

        // --- Console super admin (US2) ---
        $app->group('/admin', function (RouteCollectorProxy $g) use ($s, $json, $body, $rf) {
            $perm = fn (string $p) => new RequirePermission($s->authz, $p, $rf, $s->audit);
            $g->get('/applications', function (Request $req, Response $res) use ($s, $json) {
                $status = (string) ($req->getQueryParams()['status'] ?? '');
                $rows = $status !== ''
                    ? $s->db->all('SELECT id, number, status, pharmacy_name, city, region, owner_last_name, license_number, created_at FROM pharmacy_applications WHERE status = ? ORDER BY created_at DESC', [$status])
                    : $s->db->all('SELECT id, number, status, pharmacy_name, city, region, owner_last_name, license_number, created_at FROM pharmacy_applications ORDER BY created_at DESC');
                return $json($res, ['items' => $rows]);
            })->add($perm('applications.review'));
            $g->get('/applications/{id}', function (Request $req, Response $res, array $a) use ($s, $json) {
                $app = $s->db->one('SELECT * FROM pharmacy_applications WHERE id = ?', [$a['id']]) ?? throw new ApiException('not_found', 404);
                $docs = $s->db->all('SELECT id, doc_type, original_name, mime, size_bytes, storage_id FROM application_documents WHERE application_id = ? AND superseded = 0', [$a['id']]);
                foreach ($docs as &$d) {
                    $d['url'] = '/admin/documents/' . $d['storage_id'] . '?' . http_build_query($s->storage->sign((string) $d['storage_id'], 300));
                    unset($d['storage_id']);
                }
                unset($app['tracking_code']);
                return $json($res, ['application' => $app, 'documents' => $docs]);
            })->add($perm('applications.review'));
            $g->post('/applications/{id}/approve', function (Request $req, Response $res, array $a) use ($s, $json, $body) {
                $b = $body($req);
                $r = $s->review->approve($a['id'], (string) $req->getAttribute('userId'), (string) ($b['plan'] ?? 'trial'), (int) ($b['pos_count'] ?? 1));
                self::drainLater($s);
                return $json($res, ['tenant_id' => $r['tenant_id']]);
            })->add($perm('applications.review'));
            $g->post('/applications/{id}/reject', function (Request $req, Response $res, array $a) use ($s, $body) {
                $b = $body($req);
                $s->review->reject($a['id'], (string) $req->getAttribute('userId'), (string) ($b['reason'] ?? ''), $b['note'] ?? null, !empty($b['allow_reapply']));
                return $res->withStatus(204);
            })->add($perm('applications.review'));
            $g->post('/applications/{id}/request-info', function (Request $req, Response $res, array $a) use ($s, $body) {
                $b = $body($req);
                $s->review->requestInfo($a['id'], (string) $req->getAttribute('userId'), (array) ($b['docs'] ?? []), (string) ($b['message'] ?? ''));
                return $res->withStatus(204);
            })->add($perm('applications.review'));

            // --- Console : tableau de bord, pharmacies, formules, facturation, signalements, modèles, audit, paramètres, pays ---
            $admin = static fn (Request $q): string => (string) $q->getAttribute('userId');
            $qs = static fn (Request $q, string $k): ?string => isset($q->getQueryParams()[$k]) ? (string) $q->getQueryParams()[$k] : null;
            $audit = static fn (Request $q, string $action, array $extra = []) => $s->audit->record($action, ['user_id' => (string) $q->getAttribute('userId')] + $extra);
            $g->get('/dashboard', fn (Request $q, Response $r) => $json($r, $s->admin->dashboard()))->add($perm('platform.manage'));
            $g->get('/pharmacies', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->pharmacies($qs($q, 'q'), $qs($q, 'status'))]))->add($perm('platform.manage'));
            $g->get('/pharmacies/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->admin->pharmacy($a['id'])))->add($perm('platform.manage'));
            $g->post('/pharmacies/{id}/suspend', function (Request $q, Response $r, array $a) use ($s, $body, $admin, $audit) {
                $s->admin->suspend($a['id'], (string) ($body($q)['reason'] ?? ''), $admin($q));
                $audit($q, 'pharmacy.suspend', ['tenant_id' => $a['id'], 'reason' => (string) ($body($q)['reason'] ?? '')]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->post('/pharmacies/{id}/reactivate', function (Request $q, Response $r, array $a) use ($s, $audit) {
                $s->admin->reactivate($a['id']);
                $audit($q, 'pharmacy.reactivate', ['tenant_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->put('/pharmacies/{id}/subscription', function (Request $q, Response $r, array $a) use ($s, $body, $audit) {
                $b = $body($q);
                $s->admin->setSubscription($a['id'], (string) ($b['plan_id'] ?? ''), (int) ($b['stations'] ?? 1), (string) ($b['status'] ?? 'trial'));
                $audit($q, 'subscription.set', ['tenant_id' => $a['id'], 'plan_id' => (string) ($b['plan_id'] ?? '')]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->get('/plans', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->plans()]))->add($perm('platform.manage'));
            $g->post('/plans', fn (Request $q, Response $r) => $json($r, ['id' => $s->admin->savePlan(null, $body($q))], 201))->add($perm('platform.manage'));
            $g->put('/plans/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $audit) {
                $s->admin->savePlan($a['id'], $body($q));
                $audit($q, 'plan.update', ['plan_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->get('/invoices', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->invoices($qs($q, 'status'))]))->add($perm('platform.manage'));
            $g->post('/invoices', function (Request $q, Response $r) use ($s, $json, $body, $audit) {
                $b = $body($q);
                $id = $s->admin->createInvoice((string) ($b['pharmacy_id'] ?? ''), (int) ($b['amount'] ?? 0), (int) ($b['due_days'] ?? 15));
                $audit($q, 'invoice.create', ['invoice_id' => $id]);
                return $json($r, ['id' => $id], 201);
            })->add($perm('platform.manage'));
            $g->post('/invoices/{id}/paid', function (Request $q, Response $r, array $a) use ($s, $body, $audit) {
                $s->admin->markPaid($a['id'], (string) ($body($q)['method'] ?? ''), (string) ($body($q)['reference'] ?? ''));
                // La pharmacie revient aussitôt sur le site public si elle était en lecture seule.
                $paid = $s->db->one('SELECT pharmacy_id FROM platform_invoices WHERE id = ?', [$a['id']]);
                $s->publicProjection->refresh((string) ($paid['pharmacy_id'] ?? ''));
                $audit($q, 'invoice.paid', ['invoice_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->post('/invoices/{id}/void', function (Request $q, Response $r, array $a) use ($s, $audit) {
                $s->admin->voidInvoice($a['id']);
                $audit($q, 'invoice.void', ['invoice_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->get('/reports', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->reports($qs($q, 'status'))]))->add($perm('platform.manage'));
            $g->get('/reviews', fn (Request $q, Response $r) => $json($r, ['items' => $s->reviews->queue($qs($q, 'status'))]))->add($perm('platform.manage'));
            $g->post('/reviews/{id}', function (Request $q, Response $r, array $a) use ($s, $body) {
                $s->reviews->moderate($a['id'], (string) ($body($q)['decision'] ?? ''), (string) $q->getAttribute('userId'));
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->post('/reports', function (Request $q, Response $r) use ($s, $json, $body) {
                $b = $body($q);
                return $json($r, ['id' => $s->admin->createReport((string) ($b['kind'] ?? 'other'), isset($b['pharmacy_id']) ? (string) $b['pharmacy_id'] : null, (string) ($b['subject'] ?? ''), isset($b['details']) ? (string) $b['details'] : null)], 201);
            })->add($perm('platform.manage'));
            $g->post('/reports/{id}/handle', function (Request $q, Response $r, array $a) use ($s, $body, $admin, $audit) {
                $b = $body($q);
                $s->admin->handleReport($a['id'], (string) ($b['decision'] ?? ''), isset($b['note']) ? (string) $b['note'] : null, $admin($q));
                $audit($q, 'report.handle', ['report_id' => $a['id'], 'decision' => (string) ($b['decision'] ?? '')]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->get('/templates', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->templates()]))->add($perm('platform.manage'));
            $g->put('/templates/{code}/{locale}', function (Request $q, Response $r, array $a) use ($s, $body, $admin, $audit) {
                $b = $body($q);
                $s->admin->saveTemplate($a['code'], $a['locale'], (string) ($b['subject'] ?? ''), (string) ($b['body'] ?? ''), $admin($q));
                $audit($q, 'template.update', ['entity' => $a['code'] . '/' . $a['locale']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->delete('/templates/{code}/{locale}', function (Request $q, Response $r, array $a) use ($s, $audit) {
                $s->admin->resetTemplate($a['code'], $a['locale']);
                $audit($q, 'template.reset', ['entity' => $a['code'] . '/' . $a['locale']]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->post('/templates/{code}/{locale}/preview', function (Request $q, Response $r, array $a) use ($s, $json, $body) {
                $b = $body($q);
                return $json($r, $s->admin->previewTemplate($a['code'], $a['locale'], isset($b['subject']) ? (string) $b['subject'] : null, isset($b['body']) ? (string) $b['body'] : null));
            })->add($perm('platform.manage'));
            $g->get('/audit', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->audit($qs($q, 'action'), $qs($q, 'tenant_id'), $qs($q, 'from'), $qs($q, 'to'), (int) ($qs($q, 'limit') ?? 100))]))->add($perm('platform.manage'));
            $g->get('/settings', fn (Request $q, Response $r) => $json($r, ['settings' => $s->admin->settings()]))->add($perm('platform.manage'));
            $g->put('/settings', function (Request $q, Response $r) use ($s, $body, $audit) {
                $s->admin->setSettings((array) ($body($q)['settings'] ?? []));
                $audit($q, 'platform.settings', []);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
            $g->get('/countries', fn (Request $q, Response $r) => $json($r, ['items' => $s->admin->countries()]))->add($perm('platform.manage'));
            $g->put('/countries/{code}', function (Request $q, Response $r, array $a) use ($s, $body, $audit) {
                $s->admin->updateCountry(strtoupper($a['code']), $body($q));
                $audit($q, 'country.update', ['entity' => strtoupper($a['code'])]);
                return $r->withStatus(204);
            })->add($perm('platform.manage'));
        })->add(new AuthMiddleware($s->jwt, $s->tenant));

        // --- Espace pharmacie : paramètres, configuration initiale, équipe (US3, US4) ---
        $app->group('/app', function (RouteCollectorProxy $g) use ($s, $json, $body, $rf) {
            $perm = fn (string $p) => new RequirePermission($s->authz, $p, $rf, $s->audit);
            $tenantId = static fn (Request $r): string => (string) ($r->getAttribute('tenantId') ?? throw new ApiException('forbidden', 403));
            $actor = static fn (Request $r): string => (string) $r->getAttribute('userId');

            $g->get('/dashboard', function (Request $q, Response $r) use ($s, $json, $actor, $tenantId) {
                $tenantId($q); // espace d'une pharmacie : jamais sans elle
                return $json($r, $s->dashboard->summary($actor($q)));
            });
            $g->get('/subscription', fn (Request $q, Response $r) => $json($r, $s->subscriptions->state($tenantId($q))));
            $g->get('/settings', fn (Request $q, Response $r) => $json($r, ['settings' => $s->setup->settings(), 'opening_hours' => $s->setup->openingHours()]))->add($perm('settings.write'));
            $g->put('/settings', function (Request $q, Response $r) use ($s, $body) {
                $s->setup->setSettings((array) ($body($q)['settings'] ?? []));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->put('/opening-hours', function (Request $q, Response $r) use ($s, $body, $tenantId) {
                $s->setup->setOpeningHours((array) ($body($q)['days'] ?? []));
                $s->publicProjection->refresh($tenantId($q));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->put('/visibility', function (Request $q, Response $r) use ($s, $body, $tenantId) {
                $s->setup->setVisibility(!empty($body($q)['visible']));
                $s->publicProjection->refresh($tenantId($q));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->get('/storefront', fn (Request $q, Response $r) => $json($r, $s->storefront->get()))->add($perm('settings.write'));
            $g->put('/storefront', function (Request $q, Response $r) use ($s, $body, $tenantId) {
                $s->storefront->save($body($q));
                $s->publicProjection->refresh($tenantId($q));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->post('/storefront/photos', function (Request $q, Response $r) use ($s, $body, $json, $tenantId) {
                $b = $body($q);
                $id = $s->storefront->addPhoto((string) ($b['name'] ?? 'photo'), (string) ($b['base64'] ?? ''));
                $s->publicProjection->refresh($tenantId($q));
                return $json($r, ['id' => $id], 201);
            })->add($perm('settings.write'));
            $g->delete('/storefront/photos/{id}', function (Request $q, Response $r, array $a) use ($s, $tenantId) {
                $s->storefront->deletePhoto($a['id']);
                $s->publicProjection->refresh($tenantId($q));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->post('/storefront/duties', function (Request $q, Response $r) use ($s, $body, $json, $tenantId) {
                $id = $s->storefront->addDuty($body($q));
                $s->publicProjection->refresh($tenantId($q));
                return $json($r, ['id' => $id], 201);
            })->add($perm('settings.write'));
            $g->delete('/storefront/duties/{id}', function (Request $q, Response $r, array $a) use ($s, $tenantId) {
                $s->storefront->deleteDuty($a['id']);
                $s->publicProjection->refresh($tenantId($q));
                return $r->withStatus(204);
            })->add($perm('settings.write'));
            $g->get('/onboarding', fn (Request $q, Response $r) => $json($r, $s->setup->onboarding()))->add($perm('settings.write'));
            $g->post('/onboarding/{step}', function (Request $q, Response $r, array $a) use ($s, $body, $json) {
                !empty($body($q)['skip']) ? $s->setup->skipStep($a['step']) : $s->setup->completeStep($a['step']);
                return $json($r, $s->setup->onboarding());
            })->add($perm('settings.write'));

            // --- Demandes patients (US22, US23) ---
            $g->get('/requests', fn (Request $q, Response $r) => $json($r, ['items' => $s->requests->queue(($q->getQueryParams()['closed'] ?? '') === '1')]))->add($perm('requests.process'));
            $g->get('/requests/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->requests->get($a['id'], $actor($q))))->add($perm('requests.process'));
            $g->get('/requests/{id}/documents/{doc}', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $d = $s->requests->document($a['id'], $a['doc']);
                $s->audit->record('request.document.read', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'entity' => 'patient_request', 'entity_id' => $a['id']]);
                $r->getBody()->write($d['bytes']);
                return $r->withHeader('Content-Type', $d['mime'])->withHeader('Content-Disposition', 'inline')->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Cache-Control', 'private, no-store');
            })->add($perm('requests.process'));
            foreach (['take', 'release', 'retake', 'ready'] as $step) {
                $g->post("/requests/{id}/$step", function (Request $q, Response $r, array $a) use ($s, $actor, $step) {
                    $s->requests->$step($a['id'], $actor($q));
                    return $r->withStatus(204);
                })->add($perm('requests.process'));
            }
            $g->post('/requests/{id}/cancel', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->requests->cancel($a['id'], $actor($q), (string) ($body($q)['reason'] ?? ''));
                return $r->withStatus(204);
            })->add($perm('requests.process'));
            $g->post('/requests/{id}/quote', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $s->requests->quote($a['id'], $actor($q), (array) ($body($q)['lines'] ?? []));
                return $json($r, $s->requests->get($a['id'], $actor($q)), 201);
            })->add($perm('requests.process'));
            $g->post('/presence', function (Request $q, Response $r) use ($s, $body, $actor) {
                $s->presence->beat($actor($q), ($body($q)['available'] ?? true) !== false);
                return $r->withStatus(204);
            })->add($perm('requests.process'));
            $g->get('/presence', fn (Request $q, Response $r) => $json($r, ['items' => $s->presence->team()]))->add($perm('requests.process'));
            $g->get('/assistant/readings', fn (Request $q, Response $r) => $json($r, $s->requests->readingUsage()))->add($perm('requests.process'));
            $g->post('/assistant/readings', fn (Request $q, Response $r) => $json($r, $s->requests->recordReading((string) ($body($q)['request_id'] ?? ''), $actor($q)), 201))->add($perm('requests.process'));
            // US25 : autonomie de l'assistant, devis automatiques et contrôles par échantillonnage.
            $g->get('/assistant/autonomy', fn (Request $q, Response $r) => $json($r, $s->autonomy->overview()))->add($perm('requests.process'));
            $g->put('/assistant/autonomy/level', function (Request $q, Response $r) use ($s, $body, $actor) {
                $b = $body($q);
                $s->autonomy->setLevel((int) ($b['level'] ?? 0), ($b['confirm'] ?? false) === true, isset($b['reason']) ? (string) $b['reason'] : null, $actor($q));
                return $r->withStatus(204);
            })->add($perm('assistant.configure'));
            $g->put('/assistant/autonomy/rules', function (Request $q, Response $r) use ($s, $body, $actor) {
                $s->autonomy->saveRules($body($q), $actor($q));
                return $r->withStatus(204);
            })->add($perm('assistant.configure'));
            $g->post('/requests/{id}/auto-quote', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $b = $body($q);
                return $json($r, $s->autonomy->autoQuote($a['id'], $actor($q), (array) ($b['lines'] ?? []), (array) ($b['anomalies'] ?? [])));
            })->add($perm('requests.process'));
            $g->get('/assistant/samples', fn (Request $q, Response $r) => $json($r, ['items' => $s->autonomy->samples()]))->add($perm('requests.process'));
            $g->post('/assistant/samples/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->autonomy->checkSample($a['id'], (string) ($body($q)['verdict'] ?? ''), $actor($q));
                return $r->withStatus(204);
            })->add($perm('requests.process'));
            $g->get('/assistant/lexicon', fn (Request $q, Response $r) => $json($r, $s->requests->lexicon()))->add($perm('requests.process'));
            $g->get('/pickups/{code}', fn (Request $q, Response $r, array $a) => $json($r, $s->requests->pickup($a['code'])))->add($perm('pickup.validate'));

            // --- Catalogue (US6) ---
            $g->get('/products', fn (Request $q, Response $r) => $json($r, $s->catalog->search((string) ($q->getQueryParams()['q'] ?? ''), array_map('strval', $q->getQueryParams()))))->add($perm('products.read'));
            $g->get('/products/export', function (Request $q, Response $r) use ($s) {
                $r->getBody()->write($s->catalogTransfer->export());
                return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="catalogue.csv"');
            })->add($perm('products.read'));
            $g->post('/products/import', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $s->audit->record('catalog.import', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId')]);
                return $json($r, $s->catalogTransfer->import((string) ($body($q)['csv'] ?? ''), $actor($q)));
            })->add($perm('products.write'));
            $g->post('/products/reference', function (Request $q, Response $r) use ($s, $json, $actor) {
                return $json($r, ['added' => $s->reference->importInto('CM', $actor($q))]);
            })->add($perm('products.write'));
            $g->get('/products/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->catalog->get($a['id'])))->add($perm('products.read'));
            $g->post('/products', fn (Request $q, Response $r) => $json($r, ['id' => $s->catalog->create($body($q), (string) $q->getAttribute('userId'))], 201))->add($perm('products.write'));
            $g->put('/products/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->catalog->update($a['id'], $body($q), $actor($q));
                return $r->withStatus(204);
            })->add($perm('products.write'));
            $g->post('/products/{id}/active', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->catalog->setActive($a['id'], !empty($body($q)['active']), $actor($q));
                return $r->withStatus(204);
            })->add($perm('products.write'));

            // --- Stock par lot (US7) ---
            $g->post('/stock/receipts', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $id = $s->stock->receive($body($q), $actor($q));
                $s->audit->record('stock.receipt', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'movement_id' => $id]);
                return $json($r, ['movement_id' => $id, 'short_dated' => $s->stock->shortDated((string) ($body($q)['expiry'] ?? '9999-12-31'))], 201);
            })->add($perm('stock.write'));
            $g->get('/stock/products/{id}/lots', fn (Request $q, Response $r, array $a) => $json($r, ['items' => $s->stock->listLots($a['id'])]))->add($perm('stock.read'));
            $g->get('/stock/products/{id}/on-hand', fn (Request $q, Response $r, array $a) => $json($r, $s->stock->onHand($a['id'])))->add($perm('stock.read'));
            // --- Patients, ordonnances et registre (US17) ---
            $g->get('/patients', fn (Request $q, Response $r) => $json($r, ['items' => $s->patientRecords->search((string) ($q->getQueryParams()['q'] ?? ''))]))->add($perm('patients.read'));
            $g->post('/patients', fn (Request $q, Response $r) => $json($r, ['id' => $s->patientRecords->save(null, $body($q), $actor($q))], 201))->add($perm('patients.write'));
            $g->get('/patients/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->patientRecords->get($a['id'])))->add($perm('patients.read'));
            $g->put('/patients/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->patientRecords->save($a['id'], $body($q), $actor($q));
                return $r->withStatus(204);
            })->add($perm('patients.write'));
            $g->post('/patients/{id}/anonymize', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->patientRecords->anonymize($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('patients.write'));
            $g->get('/patients/{id}/history', fn (Request $q, Response $r, array $a) => $json($r, ['items' => $s->patientRecords->history($a['id'])]))->add($perm('patients.read'));
            $g->post('/patients/{id}/allergy-check', fn (Request $q, Response $r, array $a) => $json($r, ['matches' => $s->patientRecords->allergyMatches($a['id'], array_map('strval', (array) ($body($q)['product_ids'] ?? [])))]))->add($perm('sales.create'));
            $g->post('/patients/{id}/prescriptions', fn (Request $q, Response $r, array $a) => $json($r, ['id' => $s->patientRecords->addPrescription($a['id'], $body($q), $actor($q))], 201))->add($perm('patients.write'));
            $g->get('/prescriptions/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->patientRecords->prescription($a['id'])))->add($perm('sales.create'));
            $g->get('/prescriptions/{id}/scan', function (Request $q, Response $r, array $a) use ($s) {
                $f = $s->patientRecords->scan($a['id']);
                $r->getBody()->write($f['bytes']);
                return $r->withHeader('Content-Type', $f['mime'])->withHeader('Cache-Control', 'private, no-store');
            })->add($perm('patients.read'));
            $g->get('/register', function (Request $q, Response $r) use ($s, $json) {
                $p = $q->getQueryParams();
                $from = (string) ($p['from'] ?? date('Y-m-01'));
                $to = (string) ($p['to'] ?? date('Y-m-d'));
                if (($p['format'] ?? '') === 'csv') {
                    $r->getBody()->write($s->patientRecords->registerCsv($from, $to));
                    return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', "attachment; filename=\"registre-stupefiants-$from-$to.csv\"");
                }
                return $json($r, ['items' => $s->patientRecords->register($from, $to)]);
            })->add($perm('narcotics.dispense'));
            // --- Notifications, export des données, consentements (US35) ---
            $g->get('/notifications', fn (Request $q, Response $r) => $json($r, $s->notifications->inbox($tenantId($q), $actor($q))));
            $g->post('/notifications/read', function (Request $q, Response $r) use ($s, $body, $tenantId, $actor) {
                $id = $body($q)['id'] ?? null;
                $s->notifications->markRead($tenantId($q), $actor($q), $id === null ? null : (string) $id);
                return $r->withStatus(204);
            });
            $g->get('/notifications/prefs', fn (Request $q, Response $r) => $json($r, ['prefs' => $s->notifications->prefs($actor($q))]));
            $g->put('/notifications/prefs', function (Request $q, Response $r) use ($s, $body, $actor) {
                $b = $body($q);
                $s->notifications->setPref($actor($q), (string) ($b['event'] ?? ''), (string) ($b['channel'] ?? ''), !empty($b['enabled']));
                return $r->withStatus(204);
            });
            $g->get('/export', function (Request $q, Response $r) use ($s, $actor) {
                $path = $s->data->exportArchive($actor($q));
                $r->getBody()->write((string) file_get_contents($path));
                @unlink($path);
                $day = date('Y-m-d');
                return $r->withHeader('Content-Type', 'application/zip')->withHeader('Content-Disposition', "attachment; filename=\"sanara-export-$day.zip\"");
            })->add($perm('settings.write'));
            $g->get('/consents', fn (Request $q, Response $r) => $json($r, ['items' => $s->data->consents()]))->add($perm('patients.read'));
            // --- Finances et export comptable (US31) ---
            $range = static function (Request $q): array {
                $p = $q->getQueryParams();
                $today = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Douala')))->format('Y-m-d');
                return [(string) ($p['from'] ?? substr($today, 0, 8) . '01'), (string) ($p['to'] ?? $today)];
            };
            $g->get('/finance/expenses', fn (Request $q, Response $r) => $json($r, ['items' => $s->finance->expenses(...$range($q))]))->add($perm('finance.read'));
            $g->post('/finance/expenses', fn (Request $q, Response $r) => $json($r, ['id' => $s->finance->addExpense($body($q), $actor($q))], 201))->add($perm('finance.write'));
            $g->post('/finance/expenses/{id}/cancel', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->finance->cancelExpense($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('finance.write'));
            $g->get('/finance/summary', function (Request $q, Response $r) use ($s, $json, $range) {
                [$from, $to] = $range($q);
                return $json($r, ['vat' => $s->finance->vat($from, $to), 'journals' => $s->finance->journals($from, $to), 'locks' => $s->finance->locks(), 'plan' => $s->finance->plan()]);
            })->add($perm('finance.read'));
            $g->get('/finance/entries', function (Request $q, Response $r) use ($s, $json, $range) {
                [$from, $to] = $range($q);
                if (($q->getQueryParams()['format'] ?? '') === 'csv') {
                    $r->getBody()->write($s->finance->entriesCsv($from, $to));
                    return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', "attachment; filename=\"ecritures-$from-$to.csv\"");
                }
                return $json($r, ['items' => $s->finance->entries($from, $to)]);
            })->add($perm('finance.read'));
            $g->post('/finance/locks', function (Request $q, Response $r) use ($s, $body, $actor) {
                $s->finance->lock((string) ($body($q)['period'] ?? ''), $actor($q));
                return $r->withStatus(204);
            })->add($perm('finance.write'));
            $g->put('/finance/plan', function (Request $q, Response $r) use ($s, $body, $actor) {
                $s->finance->setPlan((array) ($body($q)['accounts'] ?? []), $actor($q));
                return $r->withStatus(204);
            })->add($perm('finance.write'));
            // --- Rapports (US30, C5) : un caissier ne voit que ses ventes ---
            $g->get('/reports/sales', function (Request $q, Response $r) use ($s, $json, $actor, $tenantId) {
                $user = $actor($q);
                $all = $s->authz->can($user, 'reports.read') || $s->authz->can($user, 'finance.read');
                if (!$all && !$s->authz->can($user, 'sales.create')) {
                    throw new ApiException('forbidden', 403);
                }
                $p = $q->getQueryParams();
                $today = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Douala')))->format('Y-m-d');
                $report = $s->reports->sales((string) ($p['from'] ?? $today), (string) ($p['to'] ?? $p['from'] ?? $today), (string) ($p['group'] ?? 'day'), $all ? null : $user);
                $format = (string) ($p['format'] ?? '');
                if ($format === 'csv') {
                    $r->getBody()->write($s->reports->salesCsv($report));
                    return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', "attachment; filename=\"ventes-{$report['from']}-{$report['to']}.csv\"");
                }
                if ($format === 'html') {
                    $name = (string) ($s->db->one('SELECT name FROM tenants WHERE id = ?', [$tenantId($q)])['name'] ?? '');
                    $r->getBody()->write($s->reports->salesHtml($report, $name));
                    return $r->withHeader('Content-Type', 'text/html; charset=utf-8');
                }
                return $json($r, $report);
            });
            $g->get('/reports/stock', fn (Request $q, Response $r) => $json($r, $s->reports->stock()))->add($perm('reports.read'));
            // --- Achats (US15, US16, H9) ---
            $g->get('/purchases/suppliers', fn (Request $q, Response $r) => $json($r, ['items' => $s->purchases->suppliers()]))->add($perm('purchases.write'));
            $g->post('/purchases/suppliers', fn (Request $q, Response $r) => $json($r, ['id' => $s->purchases->saveSupplier(null, $body($q), $actor($q))], 201))->add($perm('purchases.write'));
            $g->put('/purchases/suppliers/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->purchases->saveSupplier($a['id'], $body($q), $actor($q));
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            $g->put('/purchases/products/{id}/supplier', function (Request $q, Response $r, array $a) use ($s, $body) {
                $v = $body($q)['supplier_id'] ?? null;
                $s->purchases->setDefaultSupplier($a['id'], $v === null || $v === '' ? null : (string) $v);
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            $g->get('/purchases/orders', fn (Request $q, Response $r) => $json($r, ['items' => $s->purchases->orders(isset($q->getQueryParams()['status']) ? (string) $q->getQueryParams()['status'] : null)]))->add($perm('purchases.write'));
            $g->post('/purchases/orders', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $b = $body($q);
                return $json($r, ['id' => $s->purchases->createOrder((string) ($b['supplier_id'] ?? ''), (array) ($b['lines'] ?? []), isset($b['note']) ? (string) $b['note'] : null, $actor($q))], 201);
            })->add($perm('purchases.write'));
            $g->get('/purchases/orders/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->purchases->order($a['id'])))->add($perm('purchases.write'));
            $g->post('/purchases/orders/{id}/send', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->purchases->sendOrder($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            $g->post('/purchases/orders/{id}/cancel', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->purchases->cancelOrder($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            $g->get('/purchases/receipts', fn (Request $q, Response $r) => $json($r, ['items' => $s->purchases->receipts()]))->add($perm('purchases.write'));
            $g->post('/purchases/receipts', fn (Request $q, Response $r) => $json($r, $s->purchases->receive($body($q), $actor($q))))->add($perm('purchases.write'));
            $g->post('/purchases/invoices', fn (Request $q, Response $r) => $json($r, $s->purchases->recordInvoice($body($q), $actor($q)), 201))->add($perm('purchases.write'));
            $g->post('/purchases/invoices/{id}/pay', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->purchases->payInvoice($a['id'], (string) ($body($q)['reference'] ?? ''), $actor($q));
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            $g->get('/purchases/debts', fn (Request $q, Response $r) => $json($r, $s->purchases->debts()))->add($perm('purchases.write'));
            $g->get('/purchases/suggestions', fn (Request $q, Response $r) => $json($r, ['items' => $s->purchases->suggestions()]))->add($perm('purchases.write'));
            $g->post('/purchases/suggestions/drafts', fn (Request $q, Response $r) => $json($r, $s->purchases->draftsFromSuggestions($actor($q))))->add($perm('purchases.write'));
            $g->get('/purchases/returns', fn (Request $q, Response $r) => $json($r, ['items' => $s->purchases->returns()]))->add($perm('purchases.write'));
            $g->post('/purchases/returns', fn (Request $q, Response $r) => $json($r, $s->purchases->returnToSupplier($body($q), $actor($q)), 201))->add($perm('purchases.write'));
            $g->post('/purchases/returns/{id}/credit', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->purchases->creditReceived($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('purchases.write'));
            // --- Transferts entre pharmacies (US9) ---
            $g->get('/stock/transfers', fn (Request $q, Response $r) => $json($r, ['items' => $s->transfers->list()]))->add($perm('stock.read'));
            $g->post('/stock/transfers', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $b = $body($q);
                return $json($r, $s->transfers->send((string) ($b['lot_id'] ?? ''), (int) ($b['qty'] ?? 0), isset($b['note']) ? (string) $b['note'] : null, $actor($q)), 201);
            })->add($perm('stock.write'));
            $g->post('/stock/transfers/receive', fn (Request $q, Response $r) => $json($r, $s->transfers->receive((string) ($body($q)['code'] ?? ''), $actor($q))))->add($perm('stock.write'));
            $g->post('/stock/transfers/{id}/cancel', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->transfers->cancel($a['id'], $actor($q));
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->get('/stock/journal', function (Request $q, Response $r) use ($s, $json) {
                $p = $q->getQueryParams();
                $today = (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Douala')))->format('Y-m-d');
                $from = (string) ($p['from'] ?? $today);
                $to = (string) ($p['to'] ?? $from);
                if (($p['format'] ?? '') === 'csv') {
                    $r->getBody()->write($s->stock->journalCsv($from, $to));
                    return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', "attachment; filename=\"mouvements-$from.csv\"");
                }
                return $json($r, ['items' => $s->stock->journal($from, $to)]);
            })->add($perm('stock.write'));
            $g->post('/stock/import', fn (Request $q, Response $r) => $json($r, $s->stock->importStart((string) ($body($q)['csv'] ?? ''), $actor($q))))->add($perm('stock.write'));
            $g->get('/stock/overview',fn (Request $q, Response $r) => $json($r, ['items' => $s->stock->overview()]))->add($perm('stock.read'));
            $g->get('/stock/alerts', fn (Request $q, Response $r) => $json($r, ['items' => $s->stock->alerts(($q->getQueryParams()['unread'] ?? '') === '1')]))->add($perm('stock.read'));
            $g->post('/stock/alerts/read', function (Request $q, Response $r) use ($s) {
                $s->stock->markAlertsRead();
                return $r->withStatus(204);
            })->add($perm('stock.read'));
            $g->get('/stock/products/{id}/movements', fn (Request $q, Response $r, array $a) => $json($r, ['items' => $s->stock->movements($a['id'])]))->add($perm('stock.read'));
            $g->post('/stock/adjustments', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $b = $body($q);
                $id = $s->stock->adjust((string) ($b['product_id'] ?? ''), (string) ($b['lot_id'] ?? ''), (int) ($b['delta'] ?? 0), (string) ($b['reason'] ?? ''), $actor($q), in_array($b['kind'] ?? '', ['breakage', 'loss', 'donation', 'sample', 'adjustment'], true) ? (string) $b['kind'] : 'adjustment');
                $s->audit->record('stock.adjust', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'movement_id' => $id]);
                return $json($r, ['movement_id' => $id], 201);
            })->add($perm('stock.write'));
            $g->post('/stock/movements/{id}/reverse', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $id = $s->stock->reverse($a['id'], (string) ($body($q)['reason'] ?? ''), $actor($q));
                $s->audit->record('stock.reverse', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'movement_id' => $id, 'reversal_of' => $a['id']]);
                return $json($r, ['movement_id' => $id], 201);
            })->add($perm('stock.write'));
            $g->post('/stock/lots/{id}/quarantine', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->stock->quarantine($a['id'], (string) ($body($q)['reason'] ?? ''), $actor($q));
                $s->audit->record('stock.quarantine', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'lot_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->post('/stock/lots/{id}/release', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->stock->release($a['id']);
                $s->audit->record('stock.release', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'lot_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->post('/stock/lots/{id}/destroy', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $b = $body($q);
                $id = $s->stock->destroy($a['id'], (int) ($b['quantity'] ?? 0), (string) ($b['reason'] ?? ''), $b['method'] ?? null, $b['witness'] ?? null, $actor($q));
                $s->audit->record('stock.destroy', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'destruction_id' => $id]);
                return $json($r, ['id' => $id], 201);
            })->add($perm('stock.destroy'));
            $g->get('/stock/destructions', fn (Request $q, Response $r) => $json($r, ['items' => $s->stock->destructions()]))->add($perm('stock.read'));
            $g->get('/stock/destructions/{id}/document', function (Request $q, Response $r, array $a) use ($s) {
                $r->getBody()->write(\Sanara\Modules\Stock\StockDocuments::destruction($s->stock->destruction($a['id'])));
                return $r->withHeader('Content-Type', 'text/html; charset=utf-8');
            })->add($perm('stock.read'));
            // --- Inventaire (US8) ---
            $g->get('/inventories', fn (Request $q, Response $r) => $json($r, ['items' => $s->inventory->all()]))->add($perm('stock.read'));
            $g->post('/inventories', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $b = $body($q);
                $id = $s->inventory->create((string) ($b['kind'] ?? 'full'), !empty($b['blind']), isset($b['family_id']) ? (string) $b['family_id'] : null, $actor($q));
                $s->audit->record('inventory.create', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'inventory_id' => $id]);
                return $json($r, ['id' => $id], 201);
            })->add($perm('stock.write'));
            $g->get('/inventories/{id}', fn (Request $q, Response $r, array $a) => $json($r, ['inventory' => $s->inventory->get($a['id']), 'lines' => $s->inventory->lines($a['id'])]))->add($perm('stock.read'));
            $g->post('/inventories/{id}/counts', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $b = $body($q);
                return $json($r, ['recorded' => $s->inventory->count($a['id'], (string) ($b['device_id'] ?? 'web'), (array) ($b['counts'] ?? []), $actor($q))]);
            })->add($perm('stock.write'));
            $g->post('/inventories/{id}/submit', function (Request $q, Response $r, array $a) use ($s) {
                $s->inventory->submit($a['id']);
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->post('/inventories/{id}/cancel', function (Request $q, Response $r, array $a) use ($s) {
                $s->inventory->cancel($a['id']);
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->get('/inventories/{id}/report', fn (Request $q, Response $r, array $a) => $json($r, $s->inventory->report($a['id'])))->add($perm('stock.read'));
            $g->get('/inventories/{id}/report.csv', function (Request $q, Response $r, array $a) use ($s) {
                $r->getBody()->write($s->inventory->reportCsv($a['id']));
                return $r->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="ecarts-inventaire.csv"');
            })->add($perm('stock.read'));
            $g->post('/inventories/{id}/validate', function (Request $q, Response $r, array $a) use ($s, $json, $actor) {
                $rep = $s->inventory->validate($a['id'], $actor($q), $s->stock);
                $s->audit->record('inventory.validate', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'inventory_id' => $a['id'], 'gap_value' => $rep['gap_value']]);
                return $json($r, $rep);
            })->add($perm('inventory.validate'));

            // --- Caisse et ventes (US10, US11) ---
            $tenantInfo = static fn (Request $q): array => $s->db->one('SELECT t.name, t.license_number, t.address, t.phone, t.currency, c.timezone FROM tenants t LEFT JOIN countries c ON c.code = t.country_code WHERE t.id = ?', [(string) $q->getAttribute('tenantId')]) ?? [];
            $emailOf = static fn (string $id): string => (string) ($s->db->one('SELECT email FROM users WHERE id = ?', [$id])['email'] ?? '');
            $html = static function (Response $r, string $page): Response {
                $r->getBody()->write($page);
                return $r->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'private, no-store');
            };
            $g->get('/cash/current', fn (Request $q, Response $r) => $json($r, ['session' => $s->cash->current($actor($q))]))->add($perm('sales.create'));
            $g->post('/cash/open', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $b = $body($q);
                $id = $s->cash->open($actor($q), (string) ($b['station'] ?? ''), (int) ($b['opening_float'] ?? 0));
                $s->audit->record('cash.open', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'session_id' => $id]);
                return $json($r, ['id' => $id], 201);
            })->add($perm('sales.create'));
            $g->get('/cash/sessions', fn (Request $q, Response $r) => $json($r, ['items' => $s->cash->sessions()]))->add($perm('cash.close'));
            $g->get('/cash/sessions/{id}/preview', fn (Request $q, Response $r, array $a) => $json($r, $s->cash->report($a['id'])))->add($perm('sales.create'));
            $g->post('/cash/sessions/{id}/close', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $sess = $s->cash->session($a['id']);
                if ($sess['opened_by'] !== $actor($q) && !$s->authz->can($actor($q), 'cash.close')) {
                    throw new ApiException('forbidden', 403);
                }
                $b = $body($q);
                $rep = $s->cash->close($a['id'], $actor($q), (array) ($b['counts'] ?? []), isset($b['reason']) ? (string) $b['reason'] : null);
                $s->audit->record('cash.close', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'session_id' => $a['id'], 'gap' => $rep['session']['gap']]);
                return $json($r, $rep);
            })->add($perm('sales.create'));
            $g->get('/cash/sessions/{id}/z', fn (Request $q, Response $r, array $a) => $html($r, \Sanara\Modules\Sales\SalesDocuments::zReport($s->cash->report($a['id']))))->add($perm('sales.create'));

            $g->post('/sales', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $sale = $s->sales->create($body($q), $actor($q));
                $s->audit->record('sale.create', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'sale_id' => $sale['id'], 'total' => $sale['total']]);
                return $json($r, $sale, 201);
            })->add($perm('sales.create'));
            $g->get('/sales', function (Request $q, Response $r) use ($s, $json, $actor) {
                $all = $s->authz->can($actor($q), 'reports.read') || $s->authz->can($actor($q), 'cash.close');
                return $json($r, ['items' => $s->sales->list($all ? null : $actor($q), ($q->getQueryParams()['date'] ?? null) ?: null)]);
            })->add($perm('sales.create'));
            $g->get('/sales/alternatives/{id}', fn (Request $q, Response $r, array $a) => $json($r, ['items' => $s->sales->alternatives($a['id'])]))->add($perm('sales.create'));
            $g->get('/sales/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->sales->get($a['id'])))->add($perm('sales.create'));
            $g->get('/sales/{id}/receipt', function (Request $q, Response $r, array $a) use ($s, $html, $tenantInfo, $emailOf) {
                $sale = $s->sales->get($a['id']);
                $pickup = $s->db->one('SELECT number FROM patient_requests WHERE tenant_id = ? AND sale_id = ?', [(string) $q->getAttribute('tenantId'), $a['id']]);
                $sale['pickup_number'] = $pickup['number'] ?? null;
                $n = $s->sales->markPrinted($a['id']);
                $page = \Sanara\Modules\Sales\SalesDocuments::receipt($sale, $tenantInfo($q), $s->setup->settings(), $emailOf((string) $sale['cashier_id']), $n > 1, isset($q->getQueryParams()['width']) ? (string) $q->getQueryParams()['width'] : null);
                return $html($r, $page);
            })->add($perm('sales.create'));
            $g->get('/sales/{id}/invoice', function (Request $q, Response $r, array $a) use ($s, $html, $tenantInfo, $emailOf) {
                $sale = $s->sales->get($a['id']);
                $num = $s->sales->invoiceNumber($a['id']);
                $dup = $s->sales->markPrinted($a['id']) > 1;
                return $html($r, \Sanara\Modules\Sales\SalesDocuments::invoice($s->sales->get($a['id']), $tenantInfo($q), $s->setup->settings(), $num, $emailOf((string) $sale['cashier_id']), $dup));
            })->add($perm('sales.create'));
            $g->post('/sales/{id}/returns', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $ret = $s->returns->create($a['id'], $body($q), $actor($q));
                $s->audit->record('sale.return', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'sale_id' => $a['id'], 'return_id' => $ret['id'], 'amount' => $ret['refund_amount'], 'restock' => $ret['restock']]);
                return $json($r, $ret, 201);
            })->add($perm('sales.create'));
            $g->get('/sales/{id}/returns', fn (Request $q, Response $r, array $a) => $json($r, ['items' => $s->returns->forSale($a['id'])]))->add($perm('sales.create'));
            $g->get('/returns/{id}/credit-note', fn (Request $q, Response $r, array $a) => $html($r, \Sanara\Modules\Sales\SalesDocuments::creditNote($s->returns->creditNote($a['id']), $tenantInfo($q))))->add($perm('sales.create'));
            // --- Comptes clients (US13) ---
            $g->get('/customers', fn (Request $q, Response $r) => $json($r, ['items' => $s->customers->search((string) ($q->getQueryParams()['q'] ?? ''))]))->add($perm('customers.read'));
            $g->post('/customers', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                $id = $s->customers->create($body($q));
                $s->audit->record('customer.create', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'entity' => 'customer', 'entity_id' => $id]);
                return $json($r, ['id' => $id], 201);
            })->add($perm('customers.write'));
            $g->post('/customers/{id}/loyalty/redeem', fn (Request $q, Response $r, array $a) => $json($r, $s->customers->redeem($a['id'], (int) ($body($q)['points'] ?? 0), $actor($q))))->add($perm('customers.write'));
            $g->get('/customers/{id}', fn (Request $q, Response $r, array $a) => $json($r, $s->customers->get($a['id'])))->add($perm('customers.read'));
            $g->post('/customers/{id}', function (Request $q, Response $r, array $a) use ($s, $body, $actor) {
                $s->customers->update($a['id'], $body($q));
                $s->audit->record('customer.update', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'entity' => 'customer', 'entity_id' => $a['id']]);
                return $r->withStatus(204);
            })->add($perm('customers.write'));
            $g->post('/customers/{id}/payments', function (Request $q, Response $r, array $a) use ($s, $json, $body, $actor) {
                $paid = $s->customers->pay($a['id'], $body($q), $actor($q));
                $s->audit->record('customer.payment', ['user_id' => $actor($q), 'tenant_id' => $q->getAttribute('tenantId'), 'entity' => 'customer', 'entity_id' => $a['id'], 'receipt' => $paid['receipt_number']]);
                return $json($r, $paid, 201);
            })->add($perm('customers.collect'));
            $g->get('/customers/{id}/receipts/{entry}', fn (Request $q, Response $r, array $a) => $html($r, \Sanara\Modules\Sales\SalesDocuments::debtReceipt($s->customers->receipt($a['id'], $a['entry']), $tenantInfo($q))))->add($perm('customers.read'));
            $g->get('/pos/held', fn (Request $q, Response $r) => $json($r, ['items' => $s->sales->held($actor($q))]))->add($perm('sales.create'));
            $g->post('/pos/held', function (Request $q, Response $r) use ($s, $json, $body, $actor) {
                return $json($r, ['id' => $s->sales->hold($actor($q), (string) ($body($q)['label'] ?? ''), $body($q)['cart'] ?? null)], 201);
            })->add($perm('sales.create'));
            $g->delete('/pos/held/{id}', function (Request $q, Response $r, array $a) use ($s, $actor) {
                $s->sales->resume($actor($q), $a['id']);
                return $r->withStatus(204);
            })->add($perm('sales.create'));
            // Collègues pouvant valider une action sensible (remise, ordonnance, retour) par PIN.
            $g->get('/approvers', function (Request $q, Response $r) use ($s, $json) {
                $perm = (string) ($q->getQueryParams()['permission'] ?? '');
                if (!in_array($perm, ['sales.discount_override', 'narcotics.dispense', 'sales.cancel'], true)) {
                    throw new ApiException('validation_failed', 422, ['fields' => ['permission' => 'invalid']]);
                }
                $out = [];
                foreach ($s->db->all("SELECT id, email, role_code FROM users WHERE tenant_id = ? AND status = 'active' ORDER BY email", [(string) $q->getAttribute('tenantId')]) as $u) {
                    if ($s->authz->can((string) $u['id'], $perm)) {
                        $out[] = ['id' => $u['id'], 'email' => $u['email'], 'role' => $u['role_code']];
                    }
                }
                return $json($r, ['items' => $out]);
            })->add($perm('sales.create'));


            $g->get('/families', fn (Request $q, Response $r) => $json($r, ['items' => $s->catalog->families()]))->add($perm('products.read'));
            $g->post('/families', fn (Request $q, Response $r) => $json($r, ['id' => $s->catalog->createFamily((string) ($body($q)['name'] ?? ''))], 201))->add($perm('products.write'));
            $g->get('/generic-groups', fn (Request $q, Response $r) => $json($r, ['items' => $s->catalog->groups()]))->add($perm('products.read'));
            $g->post('/generic-groups', fn (Request $q, Response $r) => $json($r, ['id' => $s->catalog->createGroup((string) ($body($q)['name'] ?? ''))], 201))->add($perm('products.write'));

            $g->get('/team', fn (Request $q, Response $r) => $json($r, ['members' => $s->team->members($tenantId($q))]))->add($perm('team.manage'));
            $g->put('/team/{id}/discount', function (Request $q, Response $r, array $a) use ($s, $body, $tenantId, $actor) {
                $s->team->setDiscountCap($tenantId($q), $actor($q), $a['id'], $body($q)['max_discount_bp'] ?? null);
                return $r->withStatus(204);
            })->add($perm('team.manage'));
            $g->get('/stations', fn(Request $q, Response $r) => $json($r, ['stations' => $s->stations->list($tenantId($q))]))->add($perm('team.manage'));
            $g->post('/stations/{id}/revoke', function (Request $q, Response $r, array $a) use ($s, $tenantId, $actor) {
                $s->stations->revoke($tenantId($q), $actor($q), $a['id']);
                return $r->withStatus(204);
            })->add($perm('team.manage'));
            $g->post('/team', function (Request $q, Response $r) use ($s, $body, $json, $tenantId, $actor) {
                return $json($r, ['id' => $s->team->invite($tenantId($q), $actor($q), $body($q))], 201);
            })->add($perm('team.manage'));
            $g->put('/team/{id}/role', function (Request $q, Response $r, array $a) use ($s, $body, $tenantId, $actor) {
                $s->team->changeRole($tenantId($q), $actor($q), $a['id'], (string) ($body($q)['role'] ?? ''));
                return $r->withStatus(204);
            })->add($perm('team.manage'));
            $g->post('/team/{id}/deactivate', function (Request $q, Response $r, array $a) use ($s, $tenantId, $actor) {
                $s->team->deactivate($tenantId($q), $actor($q), $a['id']);
                return $r->withStatus(204);
            })->add($perm('team.manage'));
            $g->post('/team/{id}/reactivate', function (Request $q, Response $r, array $a) use ($s, $tenantId, $actor) {
                $s->team->reactivate($tenantId($q), $actor($q), $a['id']);
                return $r->withStatus(204);
            })->add($perm('team.manage'));
            $g->put('/team/{id}/permissions/{code}', function (Request $q, Response $r, array $a) use ($s, $body, $tenantId, $actor) {
                $s->team->setOverride($tenantId($q), $actor($q), $a['id'], $a['code'], !empty($body($q)['granted']));
                return $r->withStatus(204);
            })->add($perm('team.manage'));
        })->add(new \Sanara\Modules\Admin\ReadOnlyGuard($s->subscriptions))->add(new AuthMiddleware($s->jwt, $s->tenant));

        // --- Synchronisation des postes hors-ligne (US28) ---
        $app->group('/sync', function (RouteCollectorProxy $g) use ($s, $json, $body, $rf) {
            $perm = fn (string $p) => new RequirePermission($s->authz, $p, $rf, $s->audit);
            $g->post('/push', fn (Request $q, Response $r) => $json($r, $s->sync->push($body($q), (string) $q->getAttribute('userId'))))->add($perm('sales.create'));
            $g->get('/conflicts', fn (Request $q, Response $r) => $json($r, ['items' => $s->sync->openConflicts()]))->add($perm('stock.read'));
            $g->post('/conflicts/{id}/resolve', function (Request $q, Response $r, array $a) use ($s) {
                $s->sync->resolveConflict($a['id'], (string) $q->getAttribute('userId'));
                return $r->withStatus(204);
            })->add($perm('stock.write'));
            $g->post('/device', function (Request $q, Response $r) use ($s, $json, $body) {
                $b = $body($q);
                return $json($r, $s->devices->register((string) $q->getAttribute('userId'), (string) ($b['deviceId'] ?? ''), (string) ($b['name'] ?? '')));
            })->add($perm('sales.create'));
            $g->get('/pull', fn (Request $q, Response $r) => $json($r, $s->sync->pull((string) ($q->getQueryParams()['cursor'] ?? ''), (int) ($q->getQueryParams()['limit'] ?? 500), (string) ($q->getQueryParams()['since'] ?? ''))))->add($perm('sales.create'));
        })->add(new AuthMiddleware($s->jwt, $s->tenant));

        // Document chiffré : accès uniquement par URL signée à durée courte.
        $app->get('/admin/documents/{id}', function (Request $req, Response $res, array $a) use ($s) {
            $q = $req->getQueryParams();
            if (!$s->storage->verify($a['id'], (int) ($q['exp'] ?? 0), (string) ($q['sig'] ?? ''))) {
                throw new ApiException('forbidden', 403);
            }
            $meta = $s->db->one('SELECT mime, original_name FROM application_documents WHERE storage_id = ?', [$a['id']]) ?? throw new ApiException('not_found', 404);
            $res->getBody()->write($s->storage->get($a['id']));
            return $res->withHeader('Content-Type', (string) $meta['mime'])->withHeader('Content-Disposition', 'inline')->withHeader('X-Content-Type-Options', 'nosniff')->withHeader('Cache-Control', 'private, no-store');
        });
    }
}
