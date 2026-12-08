<?php

/**
 * - Zoznam trás API jadra pod základom rzv/v1 (cesty a mená sa nemenia).
 * - Rýchlu opravu z Kontroly zatiaľ obsluhuje vrstva (napojenie na Listino).
 * - Návrat z prihlásenia Google ostal koncovým bodom vrstvy (admin-post rezervacie_google_oauth).
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

final class Routes
{
    /**
     * @return list<Route>
     */
    public static function all(): array
    {
        $p = Route::PUBLIC;
        $m = Route::MANAGER;
        $c = Route::CALENDAR;
        $s = Route::SETTINGS;
        $t = [
            ['/catalog', 'GET', PublicApi::class, 'catalog', $p],
            ['/days', 'GET', PublicApi::class, 'days', $p],
            ['/times', 'GET', PublicApi::class, 'times', $p],
            ['/bookings', 'POST', PublicApi::class, 'book', $p],
            ['/waitlist', 'POST', PublicApi::class, 'waitlist', $p],
            ['/manage/(?P<token>[a-zA-Z0-9]+)', 'GET', PublicApi::class, 'manageGet', $p],
            ['/manage/(?P<token>[a-zA-Z0-9]+)/cancel', 'POST', PublicApi::class, 'manageCancel', $p],
            ['/manage/(?P<token>[a-zA-Z0-9]+)/pay', 'POST', PaymentApi::class, 'managePay', $p],
            ['/quote', 'POST', PaymentApi::class, 'quote', $p],
            ['/pay/(?P<id>\d+)', 'GET', PaymentApi::class, 'payRedirect', $p],
            ['/qr/(?P<id>\d+)', 'GET', PaymentApi::class, 'qrPage', $p],
            ['/stripe/return', 'GET', PaymentApi::class, 'stripeReturn', $p],
            ['/stripe/webhook', 'POST', PaymentApi::class, 'stripeWebhook', $p],
            ['/voucher-types', 'GET', PaymentApi::class, 'voucherTypes', $p],
            ['/vouchers/order', 'POST', PaymentApi::class, 'voucherOrder', $p],
            ['/admin/payments', 'POST', PaymentApi::class, 'adminPayment', $m],
            ['/admin/payments/(?P<id>\d+)/paid', 'POST', PaymentApi::class, 'adminPaymentPaid', $m],
            ['/admin/vouchers/(?P<id>\d+)/paid', 'POST', PaymentApi::class, 'adminVoucherPaid', $m],
            ['/admin/bootstrap', 'GET', AdminApi::class, 'bootstrap', $c],
            ['/admin/calendar', 'GET', AdminApi::class, 'calendar', $c],
            ['/admin/times', 'GET', AdminApi::class, 'times', $c],
            ['/admin/bookings', 'POST', AdminApi::class, 'create', $c],
            ['/admin/bookings/(?P<id>\d+)', 'GET', AdminApi::class, 'get', $c],
            ['/admin/bookings/(?P<id>\d+)', 'POST', AdminApi::class, 'update', $c],
            ['/admin/customers', 'GET', AdminApi::class, 'customers', $c],
            ['/admin/blocked', 'POST', AdminApi::class, 'block', $c],
            ['/admin/blocked/(?P<id>\d+)', 'DELETE', AdminApi::class, 'unblock', $c],
            ['/admin/tree', 'GET', CatalogApi::class, 'tree', $m],
            ['/admin/tree', 'POST', CatalogApi::class, 'saveTree', $m],
            ['/admin/settings', 'GET', SettingsApi::class, 'get', $s],
            ['/admin/settings', 'POST', SettingsApi::class, 'save', $s],
            ['/admin/crud/(?P<slug>[a-z0-9-]+)', 'GET', CrudApi::class, 'list', $m],
            ['/admin/crud/(?P<slug>[a-z0-9-]+)/form', 'GET', CrudApi::class, 'form', $m],
            ['/admin/crud/(?P<slug>[a-z0-9-]+)/save', 'POST', CrudApi::class, 'save', $m],
            ['/admin/crud/(?P<slug>[a-z0-9-]+)/delete', 'POST', CrudApi::class, 'delete', $m],
            ['/admin/crud/(?P<slug>[a-z0-9-]+)/action', 'POST', CrudApi::class, 'action', $m],
            ['/admin/payments', 'GET', CrudApi::class, 'payments', $m],
            ['/admin/stats', 'GET', StatsApi::class, 'get', $m],
            ['/admin/bookings', 'GET', ListsApi::class, 'bookings', $m],
            ['/admin/bookings/(?P<id>\d+)/status', 'POST', ListsApi::class, 'status', $m],
            ['/admin/export', 'GET', ListsApi::class, 'export', $m],
            ['/admin/waitlist', 'GET', ListsApi::class, 'waitlist', $m],
            ['/admin/waitlist/(?P<id>\d+)/delete', 'POST', ListsApi::class, 'waitlistDelete', $m],
            ['/admin/ratings', 'GET', ListsApi::class, 'ratings', $m],
            ['/admin/ratings/(?P<id>\d+)/status', 'POST', ListsApi::class, 'ratingStatus', $m],
            ['/admin/ratings/(?P<id>\d+)/delete', 'POST', ListsApi::class, 'ratingDelete', $m],
            ['/admin/ratings/(?P<id>\d+)/reply', 'POST', ListsApi::class, 'ratingReply', $m],
            ['/admin/health', 'GET', HealthApi::class, 'get', $m],
            ['/admin/sync', 'GET', SyncApi::class, 'list', $s],
            ['/admin/sync/form', 'GET', SyncApi::class, 'form', $s],
            ['/admin/sync/save', 'POST', SyncApi::class, 'save', $s],
            ['/admin/sync/(?P<id>\d+)/delete', 'POST', SyncApi::class, 'delete', $s],
            ['/admin/sync/(?P<id>\d+)/now', 'POST', SyncApi::class, 'now', $s],
            ['/admin/sync/google-app', 'POST', SyncApi::class, 'googleApp', $s],
            ['/admin/sync/google-connect', 'POST', SyncApi::class, 'googleConnect', $s],
        ];
        return array_map(fn(array $r): Route => new Route($r[0], $r[1], $r[2], $r[3], $r[4]), $t);
    }
}
