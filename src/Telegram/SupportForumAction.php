<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

enum SupportForumAction: string
{
    case Reply = 'reply';
    case Template = 'template';
    case Close = 'close';
}
