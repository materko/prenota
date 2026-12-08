<?php

/**
 * - Jedna trasa API: cesta, metóda HTTP, obsluha v triede jadra a prístup.
 * - Cesta je regulárny výraz v tvare WordPressu, napr. /manage/(?P<token>[a-zA-Z0-9]+).
 * - Prístup: public (každý), manager (správca), calendar (správca alebo pracovník).
 * - Prístup settings má ten, kto smie meniť nastavenia firmy (Actor::settings, vo WordPresse manage_options).
 */

declare(strict_types=1);

namespace Prenota\Core\Api;

use Prenota\Core\Auth\Actor;

final class Route
{
    public const PUBLIC   = 'public';
    public const MANAGER  = 'manager';
    public const CALENDAR = 'calendar';
    public const SETTINGS = 'settings';

    /**
     * @param class-string $class  Trieda obsluhy (služba jadra, $k->get()).
     * @param string       $action Metóda obsluhy s parametrom Request.
     */
    public function __construct(
        private string $path,
        private string $method,
        private string $class,
        private string $action,
        private string $access
    ) {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function method(): string
    {
        return $this->method;
    }

    /**
     * @return class-string
     */
    public function handlerClass(): string
    {
        return $this->class;
    }

    public function action(): string
    {
        return $this->action;
    }

    public function access(): string
    {
        return $this->access;
    }

    /**
     * Či smie aktér trasu volať.
     */
    public function allows(Actor $actor): bool
    {
        return match ($this->access) {
            self::PUBLIC   => true,
            self::MANAGER  => $actor->isManager(),
            self::CALENDAR => $actor->calendar(),
            self::SETTINGS => $actor->settings(),
            default        => false,
        };
    }

    /**
     * Parametre z cesty, ak metóda a cesta zodpovedajú trase, inak null.
     *
     * @return array<string,string>|null
     */
    public function match(string $method, string $path): ?array
    {
        if (strtoupper($method) !== $this->method) {
            return null;
        }
        if (!preg_match('@^' . $this->path . '$@', $path, $m)) {
            return null;
        }
        return array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
    }
}
