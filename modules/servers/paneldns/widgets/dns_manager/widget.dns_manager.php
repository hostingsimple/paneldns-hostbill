<?php

/**
 * WIDGET-01: the customer's DNS manager as a HostBill "client function". Staff switch it on per
 * product, under Client Functions; HostBill calls clientFunction() when the customer opens it,
 * with the module loaded for that service, and shows the text it returns.
 *
 * Sources: https://web.archive.org/web/20120611053005/http://dev.hostbillapp.com/dev-kit/provisioning-modules/client-area/
 * and https://github.com/HostBill-zz/oop_devkit (advancedexample/widgets/rebootsample), both 2012;
 * https://hostbill.atlassian.net/wiki/spaces/DOCS/pages/352845825 (2026) for Client Functions.
 *
 * File: includes/modules/Hosting/paneldns/widgets/dns_manager/widget.dns_manager.php
 */

// Opened on its own, not by HostBill.
if (!class_exists('HostingWidget')) {
    return;
}

class widget_dns_manager extends HostingWidget
{
    /** For staff. */
    protected $description = 'DNS manager: customers manage their domains and DNS records';

    /** For customers, so without the PanelDNS name. */
    protected $widgetfullname = 'DNS Manager';

    /** @param object $module the module, loaded by HostBill */
    public function clientFunction(&$module)
    {
        try {
            if (is_object($module) && method_exists($module, 'clientArea')) {
                return $module->clientArea();
            }
            error_log('[paneldns-hostbill] customer page: HostBill gave no module');
        } catch (\Throwable $e) {
            error_log('[paneldns-hostbill] customer page stopped: ' . get_class($e) . ' at line ' . $e->getLine());
        }
        return '<div class="alert alert-danger">This page is not available right now. Please try again, or contact support.</div>';
    }
}
