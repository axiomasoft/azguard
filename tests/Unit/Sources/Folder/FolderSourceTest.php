<?php

declare(strict_types=1);

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Sources\Folder\FolderSource;
use AzGuard\Sources\Folder\Internal\PanelDiscovery;
use AzGuard\Sources\Folder\Internal\PhpFileScanner;
use AzGuard\Tests\Fixtures\Panels\AdminPanel;
use AzGuard\Tests\Fixtures\Panels\PanelWorld;

it('configures the built-in folder source once and keeps a clone of folder names', function (): void {
    $source = FolderSource::make();
    $named = $source->folders(roles: 'Codes');

    expect($source->id())->toBe('folder')
        ->and($source->isDynamic())->toBeFalse()
        ->and($source)->not->toBe($named)
        ->and($source->folderNames()['roles'])->toBeNull()
        ->and($named->folderNames()['roles'])->toBe('Codes');
});

it('rejects a second folder source and folder names that sit on top of each other', function (): void {
    expect(fn () => PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel->permissions([
            FolderSource::make(),
            FolderSource::make()->folders(roles: 'Codes'),
        ]),
    ]))->toThrow(DefinitionException::class, 'more than one folder source')
        ->and(fn () => PanelWorld::compile([
            AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel->permissions([
                FolderSource::make()->folders(permissions: 'Same', policies: 'Same'),
            ]),
        ]))->toThrow(InvalidConfigurationException::class, 'must be different');
});

it('rejects traversal, wildcard, backslash, absolute, empty and null-byte folder names', function (string $invalid): void {
    expect(fn () => FolderSource::make()->folders(permissions: $invalid))
        ->toThrow(InvalidConfigurationException::class)
        ->and(fn () => FolderSource::make()->folders(policies: $invalid))
        ->toThrow(InvalidConfigurationException::class)
        ->and(fn () => FolderSource::make()->folders(roles: $invalid))
        ->toThrow(InvalidConfigurationException::class)
        ->and(fn () => FolderSource::make()->folders(abilities: $invalid))
        ->toThrow(InvalidConfigurationException::class)
        ->and(fn () => PanelDiscovery::validateFolder('roles', $invalid))
        ->toThrow(InvalidConfigurationException::class);
})->with([
    'parent traversal' => '../Outside',
    'nested traversal' => 'Sub/../Policies',
    'glob star' => 'Roles*',
    'glob question' => 'Roles?',
    'glob bracket' => 'Roles[a]',
    'backslash' => 'Sub\\Policies',
    'absolute' => '/Outside',
    'empty' => '',
    'null byte' => "Roles\0",
]);

it('ignores symlinked PHP files and symlinked directories escaping the discovery root', function (): void {
    $base = sys_get_temp_dir().'/azguard-symlink-'.bin2hex(random_bytes(6));
    $root = $base.'/panel';
    $permissions = $root.'/Permissions';
    $roles = $root.'/Roles';
    $outside = $base.'/outside';

    mkdir($permissions, 0777, true);
    mkdir($roles, 0777, true);
    mkdir($outside, 0777, true);

    $regularPermission = $permissions.'/ValidPermission.php';
    $regularRole = $roles.'/ValidRole.php';
    $outsideFile = $outside.'/Escaped.php';
    $symlinkedPermission = $permissions.'/EscapedLink.php';
    $symlinkedRole = $roles.'/EscapedRoleLink.php';
    $symlinkedDir = $root.'/SymlinkedPolicies';

    file_put_contents($regularPermission, "<?php\n");
    file_put_contents($regularRole, "<?php\n");
    file_put_contents($outsideFile, "<?php\n");
    symlink($outsideFile, $symlinkedPermission);
    symlink($outsideFile, $symlinkedRole);
    symlink($outside, $symlinkedDir);

    try {
        expect(PhpFileScanner::phpFiles($permissions, true, $root))
            ->toBe([realpath($regularPermission)])
            ->and(PhpFileScanner::phpFiles($roles, false, $root))
            ->toBe([realpath($regularRole)])
            ->and(PhpFileScanner::phpFiles($symlinkedDir, true, $root))
            ->toBe([]);
    } finally {
        @unlink($symlinkedPermission);
        @unlink($symlinkedRole);
        @unlink($symlinkedDir);
        @unlink($regularPermission);
        @unlink($regularRole);
        @unlink($outsideFile);
        @rmdir($permissions);
        @rmdir($roles);
        @rmdir($root);
        @rmdir($outside);
        @rmdir($base);
    }
});
