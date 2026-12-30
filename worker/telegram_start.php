<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/src/bootstrap-cli.php';

$lock = fopen(dirname(__DIR__).'/storage/telegram-start.lock','c');
if (!$lock) exit(1);
if (!flock($lock, LOCK_EX | LOCK_NB)) exit;
try {
    \App\Services\TelegramStart::poll();
} catch (Throwable $e) {
    fwrite(STDERR, 'Telegram start poll failed: '.get_class($e).' code '.(int)$e->getCode().PHP_EOL);
    exit(1);
}
