<?php
namespace App;
interface NotificationTransport
{
    public function send(array $delivery, array $context): void;
}
