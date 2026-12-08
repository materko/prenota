<?php

/**
 * - Prenota pre Grav: rezervácie bez WordPressu, jadro Prenota s databázou SQLite v user/data/prenota/.
 * - Jadro je v priečinku core/ pluginu (kópia core/src), formulár v assets/ a preklady v languages/ (z rezervacie/).
 * - REST API jadra beží pod nastavením rest_prefix (predvolene /api/rzv/v1) s odpoveďami v tvare REST WordPressu.
 * - Formulár vloží shortcode [prenota] (plugin shortcode-core) alebo funkcia Twig prenota().
 * - Režim remote (nastavenie mode: remote a site) vloží formulár z iného webu s pluginom pre WordPress.
 * - Pripomienky, platby a synchronizácia kalendárov bežia v Grav Scheduler (úloha prenota-cron každých 15 minút).
 * - Grav Scheduler potrebuje v systémovom crone riadok z príkazu bin/grav scheduler -i.
 * - Ten riadok spúšťa bin/grav scheduler každú minútu.
 * - E-maily idú cez plugin Email (Grav).
 * - Administrácia (admin-ui) je pod nastavením admin_route (predvolene /prenota-admin) pre prihlásené účty.
 * - Poukážka na tlač, hodnotenie a odber .ics sú na adresách ako vo WordPresse (?rzv_voucher, ?rzv_rate, ?rzv_ical).
 * - Oprávnenia prenota.manage, prenota.settings a prenota.calendar sú v permissions.yaml; Grav ich ponúkne pri účtoch.
 */

// Grav načíta len tento súbor, preto tu je aj zavádzač tried pluginu a jadra.
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols

declare(strict_types=1);

namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Events\PermissionsRegisterEvent;
use Grav\Framework\Acl\PermissionsReader;
use Grav\Plugin\Prenota\AdminPage;
use Grav\Plugin\Prenota\Form;
use Grav\Plugin\Prenota\Layer;
use Grav\Plugin\Prenota\Pages;
use Grav\Plugin\Prenota\Rest;
use RocketTheme\Toolbox\Event\Event;

spl_autoload_register(
    static function (string $class): void {
        foreach (['Prenota\\Core\\' => '/core/', 'Grav\\Plugin\\Prenota\\' => '/classes/'] as $ns => $dir) {
            if (str_starts_with($class, $ns)) {
                $file = __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($ns))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
                return;
            }
        }
    }
);
require_once __DIR__ . '/core/functions.php';

class PrenotaPlugin extends Plugin
{
    /**
     * @return array<string,array<int,int|string>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            // Po pluginoch s prioritou 0 (Email zaregistruje $grav['Email'], Login používateľa).
            'onPluginsInitialized'   => ['onPluginsInitialized', -100],
            'onSchedulerInitialized' => ['onSchedulerInitialized', 0],
            PermissionsRegisterEvent::class => ['onRegisterPermissions', 0],
        ];
    }

    /**
     * Oprávnenia prenota.* pre účty Grav (permissions.yaml).
     */
    public function onRegisterPermissions(PermissionsRegisterEvent $event): void
    {
        $event->permissions->addActions(PermissionsReader::fromYaml('plugin://prenota/permissions.yaml'));
    }

    /**
     * Požiadavka na REST API, administráciu alebo samostatnú stránku jadra dostane odpoveď hneď.
     * Inak sa pripoja shortcode, Twig a výstup.
     */
    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            return;
        }
        $route = Rest::route($this->grav);
        if (null !== $route) {
            $this->enable(['onShutdown' => ['onShutdown', 0]]);
            $this->grav->close(Rest::handle($this->grav, $route));
        }
        $page = AdminPage::route($this->grav);
        if (null !== $page) {
            $this->enable(['onShutdown' => ['onShutdown', 0]]);
            $this->grav->close(AdminPage::handle($this->grav, $page));
        }
        $standalone = Pages::handle($this->grav, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $_POST);
        if (null !== $standalone) {
            $this->enable(['onShutdown' => ['onShutdown', 0]]);
            $this->grav->close($standalone);
        }
        $this->enable([
            'onShortcodeHandlers' => ['onShortcodeHandlers', 0],
            'onTwigInitialized'   => ['onTwigInitialized', 0],
            'onOutputGenerated'   => ['onOutputGenerated', 0],
        ]);
    }

    /**
     * Shortcode [prenota].
     */
    public function onShortcodeHandlers(): void
    {
        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/shortcodes');
    }

    /**
     * Funkcia Twig prenota({service: 3}) s rovnakými parametrami ako shortcode.
     */
    public function onTwigInitialized(): void
    {
        $this->grav['twig']->twig()->addFunction(
            new \Twig\TwigFunction(
                'prenota',
                fn (array $params = []): string => Form::shortcode($this->grav, $params),
                ['is_safe' => ['html']]
            )
        );
    }

    /**
     * Formuláre na stránke sa zostavia pri každej požiadavke (obsah stránky môže byť v cache).
     */
    public function onOutputGenerated(): void
    {
        $this->grav->output = Form::render($this->grav, (string) $this->grav->output);
    }

    /**
     * Po odpovedi REST spustí naplánované jednorazové úlohy (napr. zápis do kalendárov).
     */
    public function onShutdown(): void
    {
        Layer::runQueue();
    }

    /**
     * Úlohy Grav Scheduler: údržba každých 15 minút a jednorazové úlohy každú minútu.
     */
    public function onSchedulerInitialized(Event $event): void
    {
        $scheduler = $event['scheduler'];
        $scheduler->addFunction([self::class, 'cronJob'], [], 'prenota-cron')->at('*/15 * * * *');
        $scheduler->addFunction([self::class, 'queueJob'], [], 'prenota-queue')->at('* * * * *');
    }

    /**
     * Úloha prenota-cron: Cron::tick() jadra (pripomienky, platby, poukážky, hodnotenia, kalendáre).
     */
    public static function cronJob(): string
    {
        return Layer::tick();
    }

    /**
     * Úloha prenota-queue: naplánované jednorazové udalosti jadra.
     */
    public static function queueJob(): string
    {
        return 'Prenota queue: ' . implode(', ', Layer::runQueue() ?: ['nothing due']);
    }
}
