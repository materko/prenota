<?php

/**
 * - Stuby tried Gravu a pluginov, ktoré volá plugin grav/prenota, len pre phpstan (dev/grav/phpstan.neon).
 * - Obsahujú len použité metódy so signatúrami podľa Grav 1.7 a 2.x.
 * - Hodnoty z kontajnera $grav['…'] sú mixed, ako v Grave.
 */

namespace Grav\Common {
    /**
     * @implements \ArrayAccess<string,mixed>
     */
    class Grav implements \ArrayAccess
    {
        /** @var mixed */
        public $output;

        /**
         * @param array<string,mixed> $values
         */
        public static function instance(array $values = []): self
        {
            return new self();
        }

        public function fireEvent(
            string $eventName,
            ?\RocketTheme\Toolbox\Event\Event $event = null
        ): \RocketTheme\Toolbox\Event\Event
        {
            return $event ?? new \RocketTheme\Toolbox\Event\Event();
        }

        public function close(object $response): void
        {
        }

        public function offsetExists(mixed $offset): bool
        {
            return true;
        }

        public function offsetGet(mixed $offset): mixed
        {
            return null;
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
        }

        public function offsetUnset(mixed $offset): void
        {
        }
    }

    class Plugin
    {
        /** @var Grav */
        protected $grav;

        /** @var mixed */
        protected $config;

        public function __construct(string $name, Grav $grav, mixed $config = null)
        {
            $this->grav = $grav;
        }

        public function isAdmin(): bool
        {
            return false;
        }

        /**
         * @param array<string,array<int,int|string>> $events
         */
        protected function enable(array $events): void
        {
        }
    }
}

namespace Grav\Common\User\Interfaces {
    interface UserInterface
    {
        public function get(string $name, mixed $default = null, ?string $separator = null): mixed;

        public function authorize(string $action, ?string $scope = null): ?bool;
    }
}

namespace Grav\Common {
    class Uri
    {
        public static function addNonce(string $url, string $action, string $nonceParamName = 'nonce'): string
        {
            return $url;
        }
    }
}

namespace Grav\Framework\Acl {
    class Permissions
    {
        /**
         * @param array<int|string,mixed> $actions
         */
        public function addActions(array $actions): void
        {
        }
    }

    class PermissionsReader
    {
        /**
         * @return array<int|string,mixed>
         */
        public static function fromYaml(string $filename): array
        {
            return [];
        }
    }
}

namespace Grav\Events {
    class PermissionsRegisterEvent
    {
        /** @var \Grav\Framework\Acl\Permissions */
        public $permissions;
    }
}

namespace Grav\Framework\Psr7 {
    class Response
    {
        /**
         * @param array<string,string|list<string>> $headers
         */
        public function __construct(int $status = 200, array $headers = [], mixed $body = null)
        {
        }
    }
}

namespace RocketTheme\Toolbox\Event {
    /**
     * @implements \ArrayAccess<string,mixed>
     */
    class Event implements \ArrayAccess
    {
        /**
         * @param array<string,mixed> $items
         */
        public function __construct(array $items = [])
        {
        }

        public function offsetExists(mixed $offset): bool
        {
            return true;
        }

        public function offsetGet(mixed $offset): mixed
        {
            return null;
        }

        public function offsetSet(mixed $offset, mixed $value): void
        {
        }

        public function offsetUnset(mixed $offset): void
        {
        }
    }
}

namespace Grav\Plugin\Shortcodes {
    abstract class Shortcode
    {
        /** @var \Grav\Common\Grav */
        protected $grav;

        /** @var mixed */
        protected $shortcode;

        abstract public function init(): void;
    }
}

namespace Thunder\Shortcode\Shortcode {
    interface ShortcodeInterface
    {
        /**
         * @return array<string,mixed>
         */
        public function getParameters(): array;
    }
}

namespace Twig {
    class TwigFunction
    {
        /**
         * @param array<string,mixed> $options
         */
        public function __construct(string $name, ?callable $callable = null, array $options = [])
        {
        }
    }
}
