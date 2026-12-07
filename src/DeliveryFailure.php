<?php
namespace App;
final class DeliveryFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $permanent = false, public readonly int $retryAfter = 0) { parent::__construct($reason); }
}
