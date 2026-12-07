<?php
namespace App;
final class FrogAssets
{
    public function __construct(private string $projectDir) {}
    public function all(): array { return json_decode(file_get_contents($this->projectDir.'/public/assets/frogs/manifest.json'), true, 16, JSON_THROW_ON_ERROR); }
    public function get(string $id): array
    {
        foreach ($this->all() as $asset) { if ($asset['id'] === $id) { return $asset; } }
        throw new \InvalidArgumentException('Unknown frog asset');
    }
}
