<?php

/**
 * - Test doplňujúcich otázok vo formulári rezervácie: výber pre službu a overenie odpovedí.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Domain\Fields;
use Prenota\Core\DomainError;
use Prenota\Core\Tests\Storage\Fixtures;
use Prenota\Core\Tests\TestKernel;

final class FieldsTest extends DomainTestCase
{
    public function testTypesAndApplies(): void
    {
        $f = (new TestKernel())->kernel->get(Fields::class);
        self::assertSame(
            ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox', 'yesno', 'confirm'],
            array_keys($f->types())
        );
        self::assertSame('Number', $f->types()['number']);
        self::assertSame(['all', 'service', 'rental', 'selected'], array_keys($f->applies()));
        self::assertSame('For all services', $f->applies()['service']);
    }

    public function testPublicMapsRowToFormShape(): void
    {
        $f   = (new TestKernel())->kernel->get(Fields::class);
        $row = [
            'id'           => 5,
            'label'        => 'Farba',
            'type'         => 'select',
            'required'     => 0,
            'options'      => "A\nB\n\n C \n",
            'help'         => null,
            'expect'       => null,
            'fail_message' => null,
        ];
        self::assertSame(
            [
                'id'       => 5,
                'label'    => 'Farba',
                'type'     => 'select',
                'required' => false,
                'options'  => ['A', 'B', 'C'],
                'help'     => '',
                'expect'   => '',
                'fail'     => 'Unfortunately, online booking is not possible with this answer. Please contact us.',
            ],
            $f->public($row)
        );

        $confirm = $f->public(['id' => 6, 'label' => 'Súhlas', 'type' => 'confirm', 'required' => 0, 'options' => '']);
        self::assertTrue($confirm['required'], 'confirm je vždy povinný');
    }

    /**
     * @dataProvider databases
     */
    public function testForServiceFiltersByScopeAndLink(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $ren = Fixtures::insert($db, 'services', ['name' => 'Sála', 'kind' => 'rental']);

        $fAll = Fixtures::insert($db, 'fields', ['label' => 'Poznámka', 'type' => 'text', 'applies' => 'all']);
        $fSvc = Fixtures::insert($db, 'fields', ['label' => 'Alergia', 'type' => 'textarea', 'applies' => 'service']);
        $fSel = Fixtures::insert($db, 'fields', ['label' => 'Vybrané', 'type' => 'confirm', 'applies' => 'selected']);
        Fixtures::insert($db, 'fields', ['label' => 'Staré', 'type' => 'text', 'applies' => 'all', 'active' => 0]);
        $db->insert('service_field', ['service_id' => $svc, 'field_id' => $fSel]);

        $f = $t->kernel->get(Fields::class);
        self::assertSame([$fAll, $fSvc, $fSel], array_column($f->forService($svc), 'id'));
        self::assertSame([$fAll], array_column($f->forService($ren), 'id'));
    }

    /**
     * @dataProvider databases
     */
    public function testValidateRequiredFieldMissing(string $driver): void
    {
        $t   = $this->kernel($driver);
        $db  = $t->kernel->db();
        $svc = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        Fixtures::insert($db, 'fields', ['label' => 'Meno', 'type' => 'text', 'required' => 1]);

        $f = $t->kernel->get(Fields::class);
        try {
            $f->validate($svc, [], false);
            self::fail('mala nastať DomainError');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('Please fill in: Meno', $e->getMessage());
            self::assertNull($e->status());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testValidateConfirmMissing(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $svc  = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $name = Fixtures::insert($db, 'fields', ['label' => 'Meno', 'type' => 'text', 'required' => 1]);
        Fixtures::insert($db, 'fields', ['label' => 'Súhlas', 'type' => 'confirm', 'required' => 0]);

        $f = $t->kernel->get(Fields::class);
        try {
            $f->validate($svc, [$name => 'Ján'], false);
            self::fail('mala nastať DomainError');
        } catch (DomainError $e) {
            self::assertSame('rzv_input', $e->errorCode());
            self::assertSame('Confirmation required: Súhlas', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testValidateExpectMismatch(string $driver): void
    {
        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $svc    = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $expect = Fixtures::insert($db, 'fields', [
            'label'        => 'Vek',
            'type'         => 'select',
            'options'      => "18+\nMenej",
            'expect'       => '18+',
            'fail_message' => 'Musíte mať 18+',
        ]);

        $f = $t->kernel->get(Fields::class);
        try {
            $f->validate($svc, [$expect => 'Menej'], false);
            self::fail('mala nastať DomainError');
        } catch (DomainError $e) {
            self::assertSame('rzv_verify', $e->errorCode());
            self::assertSame('Vek – Musíte mať 18+', $e->getMessage());
        }
    }

    /**
     * @dataProvider databases
     */
    public function testValidateNormalisesAndSkipsEmptyOptional(string $driver): void
    {
        $t    = $this->kernel($driver);
        $db   = $t->kernel->db();
        $svc  = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        $name = Fixtures::insert($db, 'fields', ['label' => 'Meno', 'type' => 'text', 'required' => 1]);
        $conf = Fixtures::insert($db, 'fields', ['label' => 'Súhlas', 'type' => 'confirm']);
        $chk  = Fixtures::insert($db, 'fields', ['label' => 'Doplnky', 'type' => 'checkbox', 'options' => "A\nB\nC"]);
        $sel  = Fixtures::insert($db, 'fields', ['label' => 'Farba', 'type' => 'select', 'options' => "Č\nModrá"]);
        $yes  = Fixtures::insert($db, 'fields', ['label' => 'Fajčiar', 'type' => 'yesno']);
        $num  = Fixtures::insert($db, 'fields', ['label' => 'Počet', 'type' => 'number']);
        $date = Fixtures::insert($db, 'fields', ['label' => 'Dátum', 'type' => 'date']);
        $skip = Fixtures::insert($db, 'fields', ['label' => 'Komentár', 'type' => 'text']);

        $f   = $t->kernel->get(Fields::class);
        $out = $f->validate($svc, [
            $name => 'Ján',
            $conf => 'true',
            $chk  => ['A', 'X', 'C'],
            $sel  => 'Modrá',
            $yes  => '1',
            $num  => '12,5',
            $date => '2027-05-01',
        ], false);

        $byId = [];
        foreach ($out as $row) {
            $byId[$row['id']] = $row['value'];
        }
        self::assertSame('Ján', $byId[$name]);
        self::assertSame('Áno', $byId[$conf]);
        self::assertSame('A, C', $byId[$chk]);
        self::assertSame('Modrá', $byId[$sel]);
        self::assertSame('Áno', $byId[$yes]);
        self::assertSame('12.5', $byId[$num]);
        self::assertSame('2027-05-01', $byId[$date]);
        self::assertArrayNotHasKey($skip, $byId, 'prázdna nepovinná otázka sa nevracia');
    }

    /**
     * @dataProvider databases
     */
    public function testValidateAdminBypassesRequiredAndExpect(string $driver): void
    {
        $t      = $this->kernel($driver);
        $db     = $t->kernel->db();
        $svc    = Fixtures::insert($db, 'services', ['name' => 'Strihanie', 'kind' => 'service']);
        Fixtures::insert($db, 'fields', ['label' => 'Meno', 'type' => 'text', 'required' => 1]);
        $expect = Fixtures::insert($db, 'fields', [
            'label'        => 'Vek',
            'type'         => 'select',
            'options'      => "18+\nMenej",
            'expect'       => '18+',
            'fail_message' => 'Musíte mať 18+',
        ]);

        $f   = $t->kernel->get(Fields::class);
        $out = $f->validate($svc, [$expect => 'Menej'], true);
        self::assertSame(['Menej'], array_column($out, 'value'));
    }
}
