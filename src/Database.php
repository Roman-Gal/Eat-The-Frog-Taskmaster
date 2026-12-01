<?php
namespace App;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
final class Database
{
    public readonly Connection $db;
    public function __construct(string $url)
    {
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse($url);
        if (($params['driver'] ?? '') === 'pdo_sqlite' && isset($params['path'])) {
            if (!is_dir(dirname($params['path']))) { mkdir(dirname($params['path']), 0700, true); }
        }
        $this->db = DriverManager::getConnection($params);
        if ($this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $this->db->executeStatement('PRAGMA foreign_keys = ON');
            $this->db->executeStatement('PRAGMA busy_timeout = 5000');
        }
    }
    public static function id(): string { return bin2hex(random_bytes(16)); }
    public static function token(): string { return bin2hex(random_bytes(32)); }
    public static function hash(string $token): string { return hash('sha256', $token); }
}
