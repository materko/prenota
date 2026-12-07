<?php

/**
 * - Test overenia, vyhľadania, uloženia a štatistík zákazníka.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Auth\Actor;
use Prenota\Core\DomainError;
use Prenota\Core\Domain\Customers;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class CustomersTest extends DomainTestCase
{
    /**
     * @dataProvider databases
     */
    public function testValidateAdminExistingCustomerReturnsRow(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $id  = Fixtures::insert($db, 'customers', ['first_name' => 'Jana', 'email' => 'jana@example.com']);
        $c   = $t->kernel->get(Customers::class);
        $row = $c->validate(['customer_id' => $id], true);
        self::assertSame((string) $id, $row['id']);
        self::assertSame('Jana', $row['first_name']);
    }

    /**
     * @dataProvider databases
     */
    public function testValidateAdminMissingCustomerThrows(string $driver): void
    {
        $t = $this->kernel($driver);
        $c = $t->kernel->get(Customers::class);
        try {
            $c->validate(['customer_id' => 999], true);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('Customer does not exist.', $e->getMessage());
            self::assertNull($e->status());
        }
    }

    public function testValidatePublicMissingFirstNameThrows(): void
    {
        $c = (new TestKernel())->kernel->get(Customers::class);
        $this->assertValidateError(
            $c,
            ['first_name' => '', 'last_name' => 'Nova', 'email' => 'a@b.com'],
            false,
            'Enter your first and last name.'
        );
    }

    public function testValidatePublicMissingLastNameThrows(): void
    {
        $c = (new TestKernel())->kernel->get(Customers::class);
        $this->assertValidateError(
            $c,
            ['first_name' => 'Jana', 'last_name' => '', 'email' => 'a@b.com'],
            false,
            'Enter your first and last name.'
        );
    }

    public function testValidatePublicInvalidEmailThrows(): void
    {
        $c = (new TestKernel())->kernel->get(Customers::class);
        $this->assertValidateError(
            $c,
            ['first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'bad'],
            false,
            'Enter a valid email address.'
        );
    }

    public function testValidatePublicInvalidPhoneWhenRequiredThrows(): void
    {
        $c = (new TestKernel(['require_phone' => true]))->kernel->get(Customers::class);
        $this->assertValidateError(
            $c,
            ['first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'a@b.com', 'phone' => '123'],
            false,
            'Enter a valid phone number.'
        );
    }

    /**
     * @dataProvider databases
     */
    public function testValidatePublicSuccessNewCustomer(string $driver): void
    {
        $c = $this->kernel($driver)->kernel->get(Customers::class);
        $r = $c->validate(
            [
                'first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana.nova@example.com',
                'phone' => '0901234567',
            ],
            false
        );
        self::assertSame('Jana', $r['first_name']);
        self::assertSame('Nova', $r['last_name']);
        self::assertSame('jana.nova@example.com', $r['email']);
        self::assertSame('+421901234567', $r['phone']);
        self::assertArrayNotHasKey('id', $r);
    }

    /**
     * @dataProvider databases
     */
    public function testValidatePublicSuccessMatchesExistingByEmail(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $id  = Fixtures::insert($db, 'customers', ['email' => 'jana.nova@example.com', 'blocked' => 1]);
        $c   = $t->kernel->get(Customers::class);
        $r   = $c->validate(['first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana.nova@example.com'], false);
        self::assertSame($id, $r['id']);
        self::assertSame(1, $r['blocked']);
    }

    /**
     * @dataProvider databases
     */
    public function testValidateAdminNewCustomerLastNameOptional(string $driver): void
    {
        $c = $this->kernel($driver)->kernel->get(Customers::class);
        $r = $c->validate(['first_name' => 'Jana', 'email' => 'not-checked'], true);
        self::assertSame('Jana', $r['first_name']);
        self::assertSame('', $r['last_name']);
    }

    /**
     * @dataProvider databases
     */
    public function testFindByEmailThenPhoneFallback(string $driver): void
    {
        $t  = $this->kernel($driver);
        $db = $t->kernel->db();
        Fixtures::insert($db, 'customers', ['email' => 'a@b.com', 'phone' => '+421900000000']);
        $c       = $t->kernel->get(Customers::class);
        $byEmail = $c->find('a@b.com', '');
        $byPhone = $c->find('', '+421900000000');
        self::assertNotNull($byEmail);
        self::assertNotNull($byPhone);
        self::assertSame('a@b.com', $byEmail['email']);
        self::assertSame('+421900000000', $byPhone['phone']);
        self::assertNull($c->find('nikto@nowhere.com', ''));
        self::assertNull($c->find('', ''));
    }

    /**
     * @dataProvider databases
     */
    public function testUpsertNewCustomerPublicSetsFormLocaleAndCreatedAt(string $driver): void
    {
        $translator = new NullTranslator('sk_SK', 'en_US');
        $t          = $this->kernel($driver, [], $translator);
        $t->actor->set(Actor::guest());
        $c  = $t->kernel->get(Customers::class);
        $id = $c->upsert(
            ['first_name' => 'Jana', 'last_name' => 'Nova', 'email' => 'jana@example.com', 'marketing' => 1]
        );
        $row = $this->customerRow($t, $id);
        self::assertSame('sk_SK', $row['locale']);
        self::assertSame('2027-03-10 14:00:00', $row['created_at']);
        self::assertSame('1', $row['marketing']);
        self::assertSame('2027-03-10 14:00:00', $row['marketing_at']);
        self::assertNull($row['user_id']);
    }

    /**
     * @dataProvider databases
     */
    public function testUpsertNewCustomerLoggedInGuestSetsUserId(string $driver): void
    {
        $t = $this->kernel($driver);
        $t->actor->set(Actor::guest(42));
        $c   = $t->kernel->get(Customers::class);
        $id  = $c->upsert(['first_name' => 'Jana', 'email' => 'guest@example.com']);
        $row = $this->customerRow($t, $id);
        self::assertSame('42', $row['user_id']);
    }

    /**
     * @dataProvider databases
     */
    public function testUpsertNewCustomerAdminUsesSiteLocaleAndSkipsUserId(string $driver): void
    {
        $translator = new NullTranslator('sk_SK', 'en_US');
        $t          = $this->kernel($driver, [], $translator);
        $t->actor->set(Actor::manager(7));
        $c   = $t->kernel->get(Customers::class);
        $id  = $c->upsert(['first_name' => 'Admin', 'email' => 'admin@example.com']);
        $row = $this->customerRow($t, $id);
        self::assertSame('en_US', $row['locale']);
        self::assertNull($row['user_id']);
    }

    /**
     * @dataProvider databases
     */
    public function testUpsertExistingCustomerUpdatesAndGrantsMarketingConsentOnce(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $id  = Fixtures::insert(
            $db,
            'customers',
            ['first_name' => 'Jana', 'phone' => '+421900000000', 'marketing' => 0]
        );
        $c   = $t->kernel->get(Customers::class);
        $rid = $c->upsert(['id' => $id, 'first_name' => 'Janka', 'phone' => '', 'marketing' => 1]);
        self::assertSame($id, $rid);
        $row = $this->customerRow($t, $id);
        self::assertSame('Janka', $row['first_name']);
        self::assertSame('+421900000000', $row['phone'], 'Empty string must not overwrite the existing value.');
        self::assertSame('2027-03-10 14:00:00', $row['marketing_at']);

        $t->clock->advance(3600);
        $c->upsert(['id' => $id, 'marketing' => 1]);
        $row2 = $this->customerRow($t, $id);
        self::assertSame('2027-03-10 14:00:00', $row2['marketing_at'], 'Second consent keeps the granted date.');
    }

    /**
     * @dataProvider phoneCases
     */
    public function testPhoneNormalization(string $input, string $expected): void
    {
        $c = (new TestKernel())->kernel->get(Customers::class);
        self::assertSame($expected, $c->phone($input));
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function phoneCases(): array
    {
        return [
            'leading 00'        => ['00421901234567', '+421901234567'],
            'leading 0, sk'     => ['0901234567', '+421901234567'],
            'already intl'      => ['+421901234567', '+421901234567'],
            'non digits kept'   => ['0901 234 567', '+421901234567'],
            'not 10 digits long rest' => ['012345', '012345'],
        ];
    }

    /**
     * @dataProvider databases
     */
    public function testStats(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $cid  = Fixtures::insert($db, 'customers');
        $book = function (string $status, int $price, int $discount, string $start) use ($db, $cid) {
            return Fixtures::insert($db, 'bookings', [
                'customer_id' => $cid, 'status' => $status, 'price' => $price,
                'discount' => $discount, 'start_at' => $start,
            ]);
        };
        $book('completed', 50, 5, '2027-01-01 10:00:00');
        $book('no_show', 30, 0, '2027-01-02 10:00:00');
        $book('cancelled', 20, 0, '2027-01-03 10:00:00');
        $c = $t->kernel->get(Customers::class);
        $s = $c->stats($cid);
        self::assertSame(3, (int) $s['total']);
        self::assertSame(1, (int) $s['completed']);
        self::assertSame(1, (int) $s['no_show']);
        self::assertSame(1, (int) $s['cancelled']);
        self::assertEqualsWithDelta(45.0, (float) $s['revenue'], 0.001);
    }

    /**
     * @param array<string,mixed> $d
     */
    private function assertValidateError(Customers $c, array $d, bool $admin, string $message): void
    {
        try {
            $c->validate($d, $admin);
            self::fail('Expected DomainError.');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame($message, $e->getMessage());
            self::assertNull($e->status());
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function customerRow(TestKernel $t, int $id): array
    {
        $row = $t->kernel->repo(Tables::class)->row('customers', $id);
        self::assertNotNull($row);
        return $row;
    }
}
