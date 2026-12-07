<?php
namespace App;
use Doctrine\DBAL\Connection;
final class Migrations
{
    public static function files(): array
    {
        $files = glob(dirname(__DIR__).'/migrations/*.{sql,php}', GLOB_BRACE); sort($files); return $files;
    }
    public static function apply(Connection $db, string $file): void
    {
        if (str_ends_with($file, '.php')) { (require $file)($db); return; }
        foreach (explode(';', file_get_contents($file)) as $sql) { if (trim($sql) !== '') { $db->executeStatement($sql); } }
    }
}
