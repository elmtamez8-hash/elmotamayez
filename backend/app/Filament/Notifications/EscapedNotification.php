<?php

declare(strict_types=1);

namespace App\Filament\Notifications;

use Closure;
use Filament\Notifications\Notification;

/**
 * Filament prints a notice's title and body as HTML, and ours carry names people chose.
 *
 * Bound over {@see Notification} in the panel provider, so no screen has to remember.
 * `false`: a notice is rebuilt from its own stored text, and must not be escaped twice.
 * An `HtmlString` still passes as HTML.
 */
class EscapedNotification extends Notification
{
    public function title(string|Closure|null $title): static
    {
        return parent::title(is_string($title) ? e($title, false) : $title);
    }

    public function body(string|Closure|null $body): static
    {
        return parent::body(is_string($body) ? e($body, false) : $body);
    }
}
