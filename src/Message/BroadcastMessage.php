<?php

declare(strict_types=1);

namespace App\Message;

final class BroadcastMessage
{
    public const PLATFORM_TELEGRAM = 'telegram';
    public const PLATFORM_BITRIX24 = 'bitrix24';

    public const MODE_TEXT = 'text';
    public const MODE_AI = 'ai';

    public function __construct(
        public readonly string $platform,
        public readonly string $mode,
        public readonly ?string $text,
        public readonly string $adminChatId
    ) {
    }
}
