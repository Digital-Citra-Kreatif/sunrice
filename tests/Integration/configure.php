<?php

declare(strict_types=1);

// Keep the skeleton's PSR-4 autoloader and framework requirements. No dev tools are needed.
[, $directory, $version] = $argv;
$manifest = $directory.'/composer.json';
$config = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
unset($config['require-dev']);
$framework = array_fill_keys(['sunrice/admin', 'sunrice/cms', 'sunrice/starter-kit'], $version);
$config['require'] += $framework + json_decode(file_get_contents(__DIR__.'/plugins.json'), true, flags: JSON_THROW_ON_ERROR);
$config['repositories'] = [[
    'type' => 'path',
    'url' => dirname(__DIR__, 2).'/packages/*',
    'options' => ['symlink' => false, 'versions' => $framework],
]];

// The candidate version is what dependents will see on Packagist after tagging.
foreach (array_slice($argv, 3) as $candidate) {
    [$path, $tag] = explode('=', $candidate, 2);
    $path = realpath($path) ?: throw new InvalidArgumentException($candidate);
    $name = json_decode(file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR)['name'];
    if (! str_starts_with($name, 'sunrice/') || isset($framework[$name])) {
        throw new InvalidArgumentException("Expected a Sunrice plugin at $path");
    }
    $config['repositories'][] = [
        'type' => 'path',
        'url' => $path,
        'options' => ['symlink' => false, 'versions' => [$name => $tag]],
    ];
    $config['require'][$name] = $tag;
}

file_put_contents($manifest, json_encode($config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$user = $directory.'/app/Models/User.php';
$model = str_replace('use HasFactory, Notifiable;', 'use HasFactory, Notifiable, \\Spatie\\Permission\\Traits\\HasRoles;', file_get_contents($user), $changes);
if ($changes !== 1) {
    throw new RuntimeException('Update the HasRoles setup for the new Laravel skeleton.');
}
file_put_contents($user, $model);
