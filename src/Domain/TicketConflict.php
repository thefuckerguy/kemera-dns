<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use RuntimeException;

final class TicketConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Тикет уже изменён другим участником. Обновите диалог и повторите действие.');
    }
}
