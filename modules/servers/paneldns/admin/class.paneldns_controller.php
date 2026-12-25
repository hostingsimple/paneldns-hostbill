<?php

/**
 * STAFF-01: what staff see of a PanelDNS service.
 *
 *   accountdetails()    HostBill calls it when staff open a service. It adds a panel below
 *                       "Account Details". HostBill's own form is around that panel, so it only
 *                       has a link, no form of its own.
 *   paneldns_service()  The page behind that link (?cmd=paneldns&action=paneldns_service&id=…),
 *                       with the staff actions.
 *
 * Sources, both 2012:
 * https://web.archive.org/web/20120611052958/http://dev.hostbillapp.com/dev-kit/provisioning-modules/admin-area/
 * https://web.archive.org/web/20120611043053/http://dev.hostbillapp.com/dev-kit/advanced-topics/hostbill-controllers/
 *
 * File: includes/modules/Hosting/paneldns/admin/class.paneldns_controller.php
 */

// Opened on its own, not by HostBill.
if (!class_exists('HBController')) {
    return;
}

class paneldns_controller extends HBController
{
    /** The module, put here by HostBill. HostBill also sets $template and $authorization. */
    public $module;

    /** @param array $params the request, with the service's hb_accounts row in 'account' */
    public function accountdetails($params)
    {
        try {
            $id = is_array($params) && is_array($params['account'] ?? null) ? (int) ($params['account']['id'] ?? 0) : 0;
            if ($id <= 0) {
                return;
            }
            $service = $this->pdnsService($id);
            if ($service !== null) {
                // The actions page opens only for a service that HostBill let this person open.
                $this->pdnsSession();
                $_SESSION['paneldns_staff'][$id] ??= bin2hex(random_bytes(24));
            }
            $this->pdnsShow($service);
            $this->template->assign('paneldns_link', $service === null ? '' : '?cmd=paneldns&action=paneldns_service&id=' . $id);
            $this->template->assign('custom_template', dirname(__DIR__) . '/templates/account.tpl');
        } catch (\Throwable $e) {
            self::pdnsLog('the staff panel stopped', $e);
        }
    }

    /** The staff actions of one service. HostBill only lets signed-in staff reach admin controllers. */
    public function paneldns_service($request)
    {
        try {
            $id    = is_scalar($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
            $token = $this->pdnsMayOpen($id);
            $said  = [];
            $found = [];
            if ($token === null) {
                $said[]  = ['ok' => false, 'text' => 'Open the service in HostBill first, then use the link in its PanelDNS panel.', 'link' => ''];
                $service = null;
            } else {
                $service = $this->pdnsService($id);
                if ($service !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                    $said    = $this->pdnsAct($service, $token);
                    $found   = $service->expired();
                    $service = $this->pdnsService($id);
                }
            }

            $groups = [];
            foreach ($service === null ? [] : $service::STAFF_ACTIONS as $name => [$label, $about, $for, $ask, $icon]) {
                $groups[$for]['title']     = $for;
                $groups[$for]['actions'][] = ['name' => $name, 'label' => $label, 'about' => $about, 'ask' => $ask, 'icon' => $icon];
            }
            foreach ([
                'paneldns_id'      => $id,
                'paneldns_token'   => (string) $token,
                'paneldns_said'    => $said,
                'paneldns_groups'  => array_values($groups),
                'paneldns_expired' => $found,
                'paneldns_count'   => count($found) === 1 ? '1 account' : count($found) . ' accounts',
                'paneldns_ids'     => implode(',', array_column($found, 'id')),
            ] as $name => $value) {
                $this->template->assign($name, $value);
            }
            $this->pdnsShow($service, $token !== null);
            $this->template->render(dirname(__DIR__) . '/templates/service.tpl', [], true);
        } catch (\Throwable $e) {
            self::pdnsLog('the staff page stopped', $e);
            echo 'This page is not available. The server\'s PHP error log says where it stopped.';
        }
    }

    /** @return list<array{ok:bool, text:string, link:string}> */
    private function pdnsAct(object $service, string $token): array
    {
        $sent   = $_POST['paneldns_token'] ?? null;
        $action = $_POST['paneldns_action'] ?? null;
        if (!is_string($sent) || !hash_equals($token, $sent)) {
            return [['ok' => false, 'text' => 'This page had expired, so nothing was done. Please try again.', 'link' => '']];
        }
        // GRACE-LIST-01: the services in the list that staff confirmed.
        $ids = $_POST['paneldns_services'] ?? '';
        $ids = is_string($ids) && preg_match('/^\d{1,10}(,\d{1,10}){0,99}$/D', $ids) === 1 ? array_map('intval', explode(',', $ids)) : [];
        return is_string($action) ? $service->staffAction($action, $ids) : [];
    }

    /** The form token of a service this person opened before, or null. */
    private function pdnsMayOpen(int $id): ?string
    {
        $login = $this->authorization ?? null;
        if (is_object($login) && is_callable([$login, 'get_login_status']) && !$login->get_login_status()) {
            return null;
        }
        $this->pdnsSession();
        $token = $_SESSION['paneldns_staff'][$id] ?? null;
        return $id > 0 && is_string($token) && $token !== '' ? $token : null;
    }

    private function pdnsSession(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
    }

    private function pdnsService(int $id): ?object
    {
        return is_object($this->module) && method_exists($this->module, 'forService') ? $this->module->forService($id) : null;
    }

    /** What both templates show: the style and, when $opened, the account. */
    private function pdnsShow(?object $service, bool $opened = true): void
    {
        $css = @file_get_contents(dirname(__DIR__) . '/templates/dns.css');
        if ($css === false) {
            error_log('[paneldns-hostbill] templates/dns.css is missing or cannot be read, so the staff pages have no style');
        }
        $this->template->assign('paneldns_css', (string) $css);
        $this->template->assign('paneldns_view', !$opened ? [] : ($service?->staffView() ?? [
            'id' => '', 'status' => 'Problem', 'tone' => 'bad', 'email' => '', 'usage' => [], 'names' => [], 'more' => '', 'missing' => '', 'version' => '',
            'problem' => 'HostBill did not give the module this service, so nothing can be shown. Is a PanelDNS server chosen for it? The server\'s PHP error log may say more.',
        ]));
    }

    private static function pdnsLog(string $what, \Throwable $e): void
    {
        error_log("[paneldns-hostbill] {$what}: " . get_class($e) . ' at line ' . $e->getLine());
    }
}
