<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Symfony\Component\Process\Process;

class PermissionTeamActivationConfigTest extends TestCase
{
    #[DataProvider('settings')]
    public function test_activation_is_local_to_environment_and_disabled_by_default(?string $value, bool $expected): void
    {
        $process = new Process([
            PHP_BINARY, '-r',
            'require "vendor/autoload.php"; $config = require "config/permission.php"; echo json_encode([$config["teams"], $config["column_names"]["team_foreign_key"]]);',
        ], base_path(), ['PERMISSION_TEAMS_ENABLED' => $value ?? false]);
        $process->mustRun();
        $this->assertSame([$expected, 'team_id'], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function settings(): array
    {
        return ['absent' => [null, false], 'empty' => ['', false], 'disabled' => ['false', false], 'enabled' => ['true', true]];
    }
}
