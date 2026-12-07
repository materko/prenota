<?php

/**
 * - Testy odosielania e-mailov: zástupné symboly, zhrnutie rezervácie, upozornenia a pripomienky.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Mailer;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class MailerTest extends DomainTestCase
{
    public function testPlaceholders(): void
    {
        $m = (new TestKernel())->kernel->get(Mailer::class);
        $p = $m->placeholders();
        self::assertSame(
            [
                '{meno}', '{priezvisko}', '{sluzba}', '{pracovnik}', '{datum}', '{cas}',
                '{trvanie}', '{cena}', '{detail}', '{odkaz}', '{prevadzka}', '{rezervacia}',
                '{platba}', '{kod}', '{poukazka}', '{platnost}',
            ],
            array_keys($p)
        );
        self::assertSame('Service name', $p['{sluzba}']);
    }

    public function testBusiness(): void
    {
        $t = new TestKernel([
            'business_name'    => 'Salón Kvet',
            'business_address' => 'Hlavná 1',
            'business_phone'   => '',
            'business_email'   => 'info@example.com',
            'email_footer'     => '',
        ]);
        $m = $t->kernel->get(Mailer::class);
        self::assertSame("Salón Kvet\nHlavná 1\ninfo@example.com", $m->business());
    }

    public function testDate(): void
    {
        $m = (new TestKernel())->kernel->get(Mailer::class);
        self::assertSame('3/10/2027 14:30', $m->date('2027-03-10 14:30:00'));
    }

    public function testSendBuildsHeadersAndRunsBodyFilter(): void
    {
        $t = new TestKernel([
            'email_from'      => 'noreply@example.com',
            'email_from_name' => 'Sal&amp;n',
            'business_email'  => 'info@example.com',
        ]);
        $t->kernel->events()->listen('rezervacie_mail_body', fn ($body) => $body . ' [x]');
        $m  = $t->kernel->get(Mailer::class);
        $ok = $m->send('zuzana@example.com', 'Predmet', 'Telo');
        self::assertTrue($ok);
        self::assertCount(1, $t->mails);
        $mail = $t->mails[0];
        self::assertSame('zuzana@example.com', $mail['to']);
        self::assertSame('Telo [x]', $mail['body']);
        self::assertContains('From: Sal&n <noreply@example.com>', $mail['headers']);
        self::assertContains('Reply-To: info@example.com', $mail['headers']);
    }

    public function testSendSkipsHeadersWithoutValidAddresses(): void
    {
        $t = new TestKernel(['email_from' => 'not-an-email', 'business_email' => '']);
        $m = $t->kernel->get(Mailer::class);
        $m->send('zuzana@example.com', 'Predmet', 'Telo');
        self::assertSame([], $t->mails[0]['headers']);
    }

    public function testAdminTextSendsToConfiguredAddresses(): void
    {
        $t = new TestKernel(['notify_admin' => true, 'notify_emails' => 'a@example.com, b@example.com']);
        $m = $t->kernel->get(Mailer::class);
        $m->adminText('Predmet', 'Telo');
        self::assertSame(['a@example.com', 'b@example.com'], $t->mails[0]['to']);
    }

    public function testAdminTextFallsBackToBusinessEmail(): void
    {
        $t = new TestKernel(['notify_admin' => true, 'notify_emails' => '', 'business_email' => 'biz@example.com']);
        $m = $t->kernel->get(Mailer::class);
        $m->adminText('Predmet', 'Telo');
        self::assertSame(['biz@example.com'], $t->mails[0]['to']);
    }

    public function testAdminTextDoesNothingWhenDisabled(): void
    {
        $t = new TestKernel(['notify_admin' => false]);
        $m = $t->kernel->get(Mailer::class);
        $m->adminText('Predmet', 'Telo');
        self::assertSame([], $t->mails);
    }

    public function testWaitlist(): void
    {
        $t = new TestKernel([
            'tpl_waitlist_subject' => 'Volne terminy {sluzba}',
            'tpl_waitlist_body'    => 'Ahoj {meno}, {sluzba} {datum} o {cas}. {prevadzka}',
        ]);
        $m = $t->kernel->get(Mailer::class);
        $m->waitlist(
            ['first_name' => 'Zuzana', 'last_name' => 'Nova', 'email' => 'zuzana@example.com', 'locale' => ''],
            ['name' => 'Strihanie'],
            '2027-03-15',
            ['09:00', '10:00', '11:00']
        );
        self::assertCount(1, $t->mails);
        self::assertSame('Volne terminy Strihanie', $t->mails[0]['subject']);
        self::assertStringContainsString(
            'Ahoj Zuzana, Strihanie 3/15/2027 o 09:00, 10:00, 11:00.',
            $t->mails[0]['body']
        );
    }

    public function testReminderDue(): void
    {
        $t   = new TestKernel(['reminder_mode' => 'hours', 'reminder_hours' => 24]);
        $m   = $t->kernel->get(Mailer::class);
        $now = $t->clock->now();
        self::assertSame(0, $m->reminderDue(['start_at' => '2027-03-20 10:00:00', 'reminder_sent' => 0], $now));
        self::assertSame(1, $m->reminderDue(['start_at' => '2027-03-11 10:00:00', 'reminder_sent' => 0], $now));
    }

    public function testDetail(): void
    {
        $m      = (new TestKernel())->kernel->get(Mailer::class);
        $detail = $m->detail($this->booking());
        self::assertStringContainsString('Service: Strihanie', $detail);
        self::assertStringContainsString('Appointment: Monday 3/15/2027, 09:00 – 09:30', $detail);
        self::assertStringContainsString('Staff member: Jana', $detail);
    }

    public function testVars(): void
    {
        $m    = (new TestKernel(['qr_enabled' => false]))->kernel->get(Mailer::class);
        $vars = $m->vars($this->booking());
        self::assertSame('Zuzana', $vars['{meno}']);
        self::assertSame('3/15/2027', $vars['{datum}']);
        self::assertSame('09:00', $vars['{cas}']);
        self::assertSame('30', $vars['{trvanie}']);
        self::assertSame('', $vars['{platba}']);
    }

    public function testAdminNewAndAdminCancelled(): void
    {
        $t = new TestKernel(['notify_admin' => true, 'business_email' => 'biz@example.com']);
        $m = $t->kernel->get(Mailer::class);
        $m->adminNew($this->booking());
        self::assertCount(1, $t->mails);
        self::assertStringContainsString('New booking', $t->mails[0]['subject']);
        $m->adminCancelled($this->booking());
        self::assertCount(2, $t->mails);
        self::assertStringContainsString('Customer cancelled the booking', $t->mails[1]['subject']);
    }

    /**
     * @dataProvider databases
     */
    public function testBookingSendsCustomerAndWorkerMailAndAttachesIcs(string $driver): void
    {
        $t = $this->kernel($driver, [
            'tpl_confirmed_subject' => 'Potvrdenie {sluzba}',
            'tpl_confirmed_body'    => 'Dobry den {meno}, termin {datum} {cas}.',
            'qr_enabled'            => false,
        ]);
        Fixtures::insert(
            $t->kernel->db(),
            'workers',
            ['id' => 7, 'name' => 'Jana', 'email' => 'jana@example.com', 'notify' => 1]
        );
        $m  = $t->kernel->get(Mailer::class);
        $b  = $this->booking(['worker_id' => 7]);
        $ok = $m->booking($b, 'confirmed');
        self::assertTrue($ok);
        self::assertCount(2, $t->mails);
        self::assertSame('zuzana@example.com', $t->mails[0]['to']);
        self::assertSame('Potvrdenie Strihanie', $t->mails[0]['subject']);
        self::assertCount(1, $t->mails[0]['attachments']);
        self::assertFileDoesNotExist($t->mails[0]['attachments'][0], 'ICS sa po odoslaní zmaže.');
        self::assertSame('jana@example.com', $t->mails[1]['to']);
    }

    /**
     * @dataProvider databases
     */
    public function testBookingSkipsWorkerWithoutNotify(string $driver): void
    {
        $t = $this->kernel($driver, ['tpl_pending_subject' => 'S', 'tpl_pending_body' => 'B']);
        Fixtures::insert(
            $t->kernel->db(),
            'workers',
            ['id' => 7, 'name' => 'Jana', 'email' => 'jana@example.com', 'notify' => 0]
        );
        $m = $t->kernel->get(Mailer::class);
        self::assertTrue($m->booking($this->booking(['worker_id' => 7, 'status' => 'pending']), 'pending'));
        self::assertCount(1, $t->mails);
    }

    public function testBookingSkipsWithoutEmail(): void
    {
        $m = (new TestKernel())->kernel->get(Mailer::class);
        self::assertFalse($m->booking($this->booking(['email' => '']), 'confirmed'));
    }

    /**
     * @dataProvider databases
     */
    public function testVoucher(string $driver): void
    {
        $t = $this->kernel($driver, [
            'tpl_voucher_subject' => 'Poukazka {kod}',
            'tpl_voucher_body'    => 'Pre {meno}, kod {kod}, platna do {platnost}.',
        ]);
        $m = $t->kernel->get(Mailer::class);
        $m->voucher($this->voucher());
        self::assertCount(1, $t->mails);
        self::assertSame('kupujuci@example.com', $t->mails[0]['to']);
        self::assertSame('Poukazka ABCD1234', $t->mails[0]['subject']);
        self::assertStringContainsString('Pre Elena, kod ABCD1234, platna do 12/31/2027.', $t->mails[0]['body']);
    }

    /**
     * @dataProvider databases
     */
    public function testVoucherOrder(string $driver): void
    {
        $t = $this->kernel($driver, [
            'tpl_voucher_order_subject' => 'Objednavka {kod}',
            'tpl_voucher_order_body'    => '{platba}',
        ]);
        $m = $t->kernel->get(Mailer::class);
        $m->voucherOrder($this->voucher());
        self::assertCount(1, $t->mails);
        self::assertSame('Objednavka ABCD1234', $t->mails[0]['subject']);
    }

    public function testVoucherSkipsWithoutValidBuyerEmail(): void
    {
        $t = new TestKernel();
        $m = $t->kernel->get(Mailer::class);
        $m->voucher($this->voucher(['buyer_email' => 'invalid']));
        self::assertSame([], $t->mails);
    }

    /**
     * @dataProvider databases
     */
    public function testCronRunsWithoutErrors(string $driver): void
    {
        $t = $this->kernel($driver, ['reminder' => false, 'auto_complete' => false, 'ratings_enabled' => false]);
        $m = $t->kernel->get(Mailer::class);
        $m->cron();
        self::assertSame([], $t->mails);
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function booking(array $override = []): array
    {
        return $override + [
            'id'             => 1,
            'token'          => 'tok123',
            'email'          => 'zuzana@example.com',
            'locale'         => '',
            'status'         => 'confirmed',
            'first_name'     => 'Zuzana',
            'last_name'      => 'Nová',
            'service_name'   => 'Strihanie',
            'worker_name'    => 'Jana',
            'worker_id'      => 0,
            'customer_id'    => 1,
            'start_at'       => '2027-03-15 09:00:00',
            'end_at'         => '2027-03-15 09:30:00',
            'created_at'     => '2027-03-01 00:00:00',
            'customer_name'  => 'Zuzana Nová',
            'phone'          => '0900123456',
            'note'           => '',
            'price'          => 0,
            'discount'       => 0,
            'paid'           => 0,
            'voucher_amount' => 0,
            'coupon_code'    => '',
            'loyalty_level'  => '',
            'addons_list'    => [],
            'answers_list'   => [],
            'reminder_sent'  => 0,
        ];
    }

    /**
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    private function voucher(array $override = []): array
    {
        return $override + [
            'id'          => 1,
            'token'       => 'voutok123',
            'buyer_email' => 'kupujuci@example.com',
            'buyer_name'  => 'Elena Kovac',
            'locale'      => '',
            'code'        => 'ABCD1234',
            'name'        => 'Darcekova poukazka',
            'price'       => 50.0,
            'discount'    => 0.0,
            'valid_to'    => '2027-12-31',
        ];
    }
}
