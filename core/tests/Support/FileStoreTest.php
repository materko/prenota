<?php

/**
 * - Test portov v súboroch pre Grav a app: FileOptions, FileConfig a OptionsScheduler.
 * - Test formátu TranslatedFormatter s mesiacmi a dňami z prekladu.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Support;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Support\FileConfig;
use Prenota\Core\Support\FileOptions;
use Prenota\Core\Support\FixedClock;
use Prenota\Core\Support\L10nTranslator;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Support\OptionsScheduler;
use Prenota\Core\Support\TranslatedFormatter;

final class FileStoreTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/prenota-files-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function testFileOptions(): void
    {
        $file = $this->dir . '/options.json';
        $a    = new FileOptions($file);
        self::assertSame('x', $a->get('missing', 'x'));
        $a->set('rzv_db_version', 6);
        $a->set('list', ['a' => [1, 2]]);
        $a->set('empty', null);
        self::assertSame(6, $a->get('rzv_db_version'));
        self::assertNull($a->get('empty', 'd'), 'uložené null nie je chýbajúci kľúč');
        $b = new FileOptions($file);
        self::assertSame(['a' => [1, 2]], $b->get('list'));
        $b->set('other', 'ž');
        $a->set('rzv_db_version', 7);
        $c = new FileOptions($file);
        self::assertSame('ž', $c->get('other'), 'set() znova načíta súbor a neprepíše cudzí kľúč');
        self::assertSame(7, $c->get('rzv_db_version'));
        $c->set('rzv_db_version', 8);
        self::assertSame(6, $b->get('rzv_db_version'), 'get() drží načítané hodnoty');
        $b->refresh();
        self::assertSame(8, $b->get('rzv_db_version'), 'po refresh() znova zo súboru');
        self::assertSame([], glob($this->dir . '/*.tmp'), 'bez dočasných súborov');
        file_put_contents($file, '{broken');
        self::assertSame([], FileOptions::read($file));
    }

    public function testFileOptionsWriteFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        FileOptions::write($this->dir . '/missing-dir/x.json', ['a' => 1]);
    }

    public function testFileConfig(): void
    {
        $file  = $this->dir . '/settings.json';
        $calls = 0;
        $lang  = 'en';
        $cfg   = new FileConfig(
            $file,
            function () use (&$calls, &$lang): array {
                $calls++;
                return ['days_ahead' => 30, 'tpl' => 'Hello ' . $lang, 'name' => 'Demo'];
            },
            fn (array $all): array => array_filter($all, fn ($v): bool => 'Hello en' !== $v && 'Hello sk' !== $v),
            function () use (&$lang): string {
                return $lang;
            }
        );
        self::assertSame(['days_ahead' => 30, 'tpl' => 'Hello en', 'name' => 'Demo'], $cfg->all());
        self::assertSame(30, $cfg->get('days_ahead'));
        self::assertSame('d', $cfg->get('missing', 'd'));
        $cfg->get('name');
        self::assertSame(1, $calls, 'predvolené hodnoty z pamäte');
        $lang = 'sk';
        self::assertSame('Hello sk', $cfg->get('tpl'), 'iný jazyk = nové predvolené texty');
        self::assertSame(2, $calls);
        $cfg->save(['days_ahead' => 14, 'tpl' => 'Hello sk', 'name' => 'Salón']);
        $saved = FileOptions::read($file);
        self::assertSame(['days_ahead' => 14, 'name' => 'Salón'], $saved, 'predvolený text sa neuloží');
        self::assertSame('Hello sk', $cfg->get('tpl'));
        $lang = 'en';
        $again = new FileConfig($file, fn (): array => ['tpl' => 'Hello en', 'days_ahead' => 30]);
        self::assertSame(['tpl' => 'Hello en', 'days_ahead' => 14, 'name' => 'Salón'], $again->all());
        $again->save(['tpl' => 'Vlastný']);
        self::assertSame(['tpl' => 'Vlastný'], FileOptions::read($file), 'bez funkcie sa uloží všetko');
    }

    public function testOptionsScheduler(): void
    {
        $clock  = FixedClock::at('2027-03-10 14:00:00', 'Europe/Bratislava');
        $opt    = new FileOptions($this->dir . '/options.json');
        $s      = new OptionsScheduler($opt, $clock);
        $events = new ListenerEvents();
        $ran    = [];
        $events->listen('push', function () use (&$ran): void {
            $ran[] = 'push';
        });
        $events->listen('later', function () use (&$ran): void {
            $ran[] = 'later';
        });
        $s->once('push');
        $s->once('push', $clock->now() + 999);
        $s->once('later', $clock->now() + 600);
        $want = ['push' => $clock->now(), 'later' => $clock->now() + 600];
        self::assertSame($want, $s->queued(), 'prvé naplánovanie platí');
        self::assertSame(['push'], $s->runDue($events));
        self::assertSame(['push'], $ran);
        self::assertSame([], $s->runDue($events), 'druhý beh nič nespustí');
        $clock->advance(600);
        $other = new OptionsScheduler(new FileOptions($this->dir . '/options.json'), $clock);
        self::assertSame(['later'], $other->runDue($events), 'zoznam je v súbore');
        self::assertSame(['push', 'later'], $ran);
        self::assertSame([], $other->queued());
    }

    public function testTranslatedFormatter(): void
    {
        $sk = [
            'plural-forms' => 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;',
            'messages'     => [
                'Wednesday'                         => 'Streda',
                "weekday abbreviation\x04Wed"       => 'St',
                "month name\x04March"               => 'marec',
            ],
        ];
        file_put_contents($this->dir . '/rezervacie-sk_SK.l10n.php', '<?php return ' . var_export($sk, true) . ';');
        $clock = FixedClock::at('2027-03-10 14:05:00', 'Europe/Bratislava');
        $t     = new L10nTranslator($this->dir, 'sk_SK');
        $f     = new TranslatedFormatter($clock, $t);
        self::assertSame('Streda, 10. 3. 2027', $f->date('l, j. n. Y', $clock->now()));
        self::assertSame('St 10. marec, mar', $f->date('D j. F, M', $clock->now()));
        self::assertSame('l 14:05 D', $f->date('\\l H:i \\D', $clock->now()), 'escapovaný znak ostane');
        self::assertSame('1 234,50', str_replace("\u{a0}", ' ', $f->number(1234.5, 2)));
        $en = new TranslatedFormatter($clock, new NullTranslator('en_US'));
        self::assertSame('Wednesday, March 10, 2027 Wed', $en->date('l, F j, Y D', $clock->now()));
        self::assertSame('1,234.50', $en->number(1234.5, 2));
        self::assertSame('2027-03-10 14:05', $en->date('Y-m-d H:i', $clock->now()));
    }
}
