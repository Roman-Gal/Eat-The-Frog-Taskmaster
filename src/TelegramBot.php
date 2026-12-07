<?php
namespace App;
final class TelegramBot
{
    public function __construct(private string $botToken, private string $environment) {}
    public function answer(array $payload): void
    {
        if ($this->environment !== 'prod') { return; }
        $options = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($payload, JSON_THROW_ON_ERROR), 'timeout' => 3, 'ignore_errors' => true]]);
        // The task transaction has already committed. A failed popup acknowledgment must not undo its result.
        @file_get_contents('https://api.telegram.org/bot'.$this->botToken.'/answerCallbackQuery', false, $options);
    }
}
