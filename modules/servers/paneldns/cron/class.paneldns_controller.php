<?php

/**
 * CRON-01: the module's part of HostBill's daily task. HostBill calls call_Daily() once a day
 * and emails the text it returns to staff.
 *
 * Source: https://web.archive.org/web/20120924071205/http://dev.hostbillapp.com/dev-kit/advanced-topics/adding-cron-to-your-modules/
 * (2012); https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/491919/Task+List (2026) says that
 * modules add tasks of their own.
 *
 * File: includes/modules/Hosting/paneldns/cron/class.paneldns_controller.php
 */

// Opened on its own, not by HostBill.
if (!class_exists('HBController')) {
    return;
}

class paneldns_controller extends HBController
{
    /** The module, put here by HostBill. It has no service and no server yet. */
    public $module;

    public function call_Daily()
    {
        try {
            if (is_object($this->module) && method_exists($this->module, 'dailyReport')) {
                return $this->module->dailyReport();
            }
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] the daily task stopped: ' . get_class($e) . ' at line ' . $e->getLine());
        }
        return 'PanelDNS: the daily task could not run, so nothing was done.';
    }
}
