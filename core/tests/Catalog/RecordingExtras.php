<?php

/**
 * - Doplnky katalógu so zapnutým cenníkom pre testy.
 * - Pamätajú si volania skip() a push(), nálezy kontroly zadá test.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Catalog;

use Prenota\Core\Catalog\CatalogExtras;

final class RecordingExtras extends CatalogExtras
{
    /**
     * @var list<list<int>>
     */
    public array $skipped = [];

    /**
     * @var list<list<array{0:string,1:int}>>
     */
    public array $pushed = [];

    /**
     * @var array<int,array<int,array{level:string,msg:string}>>
     */
    public array $issues = [];

    public function __construct(private bool $enabled, private bool $twoWay)
    {
    }

    public function priceList(): array
    {
        return ['enabled' => $this->enabled, 'two_way' => $this->twoWay, 'url' => 'u', 'settings' => 's'];
    }

    public function issuesByService(): array
    {
        return $this->issues;
    }

    public function counts(): array
    {
        return ['error' => 1, 'warn' => 2, 'info' => 3];
    }

    public function skip(array $cennikIds): void
    {
        $this->skipped[] = $cennikIds;
    }

    public function push(array $refs): int
    {
        $this->pushed[] = $refs;
        return count($refs);
    }
}
