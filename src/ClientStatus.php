<?php

declare(strict_types=1);

namespace Reflag;

enum ClientStatus: string
{
    /** No definitions have been loaded yet in this process. */
    case New = 'new';

    /** Live definitions are loaded. They may be awaiting a background refresh. */
    case Ready = 'ready';

    /** Definitions came from the fallback provider because Reflag was unreachable. */
    case Fallback = 'fallback';

    /** No definitions are available; reads return defaults and overrides. */
    case Degraded = 'degraded';

    /** Offline mode: no network I/O. */
    case Offline = 'offline';
}
