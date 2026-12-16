<?php

use Symfony\Component\Yaml\Yaml;

require dirname(__DIR__).'/vendor/autoload.php';

$base = dirname(__DIR__);
$source = Yaml::parseFile($base.'/openapi.yaml');
$paths = array_filter($source['paths'], static fn (string $path): bool => str_starts_with($path, '/public/') && ($path === '/public/openapi.json' || in_array(['serviceKey' => []], reset($source['paths'][$path])['security'] ?? [], true)),
    ARRAY_FILTER_USE_KEY,
);
$schemas = array_filter($source['components']['schemas'], static fn (string $name): bool => str_starts_with($name, 'Public'), ARRAY_FILTER_USE_KEY);
$public = [
    'openapi' => $source['openapi'],
    'info' => [
        'title' => 'BPM Btech — API e webhooks',
        'version' => '1.0.0',
        'description' => 'API de integração por conta de serviço. Para webhooks, valide HMAC-SHA256 sobre timestamp, ponto e corpo bruto.',
    ],
    'servers' => $source['servers'],
    'tags' => $source['tags'],
    'paths' => $paths,
    'webhooks' => $source['webhooks'],
    'components' => [
        'securitySchemes' => ['serviceKey' => $source['components']['securitySchemes']['serviceKey']],
        'schemas' => $schemas,
    ],
];

file_put_contents($base.'/resources/public-api/openapi.json', json_encode($public, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
