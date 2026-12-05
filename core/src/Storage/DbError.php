<?php

/**
 * - Chyba databázy (zlý SQL, porušený kľúč, stratené spojenie). Správa je od databázy.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

final class DbError extends \RuntimeException
{
}
