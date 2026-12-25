<?php

declare(strict_types=1);

namespace Dotify\Lumos\Database;

/** The database could not be opened: a short outage of the host, not a fault of the page (App::handle). */
final class DatabaseUnavailable extends \RuntimeException
{
}
