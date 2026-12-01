<?php
namespace App;
final class Problem extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly array $details = []) { parent::__construct($message); }
}
