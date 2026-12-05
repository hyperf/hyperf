<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace Hyperf\Swagger;

use Hyperf\Codec\Json;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Swagger\Processor\BuildPathsProcessor;
use InvalidArgumentException;
use OpenApi\Processors;
use Symfony\Component\Yaml\Yaml;

class Generator
{
    public function __construct(public ConfigInterface $config)
    {
    }

    public function generate(): void
    {
        $paths = $this->config->get('swagger.scan.paths', null);
        if ($paths === null) {
            $paths = $this->config->get('annotations.scan.paths', []);
        }

        $userProcessors = $this->config->get('swagger.processors', []);
        if (! is_array($userProcessors)) {
            throw new InvalidArgumentException('The processors of swagger must be array.');
        }

        $servers = (array) $this->config->get('swagger.server', []);

        $generator = new \OpenApi\Generator();
        /* @phpstan-ignore-next-line */
        if (method_exists($generator, 'setProcessors')) {
            /* @phpstan-ignore-next-line */
            $generator->setAliases(\OpenApi\Generator::DEFAULT_ALIASES)
                ->setNamespaces(\OpenApi\Generator::DEFAULT_NAMESPACES)
                ->setProcessors([
                    new Processors\DocBlockDescriptions(),
                    new Processors\MergeIntoOpenApi(),
                    new Processors\MergeIntoComponents(),
                    new Processors\ExpandClasses(),
                    new Processors\ExpandInterfaces(),
                    new Processors\ExpandTraits(),
                    new Processors\ExpandEnums(),
                    new Processors\AugmentSchemas(),
                    new Processors\AugmentProperties(),
                    new BuildPathsProcessor(),
                    new Processors\AugmentParameters(),
                    new Processors\AugmentRefs(),
                    new Processors\MergeJsonContent(),
                    new Processors\MergeXmlContent(),
                    new Processors\OperationId(),
                    new Processors\CleanUnmerged(),
                    ...$userProcessors,
                ]);
        } else {
            // swagger-php 6 replaced setProcessors() with a configurable pipeline.
            $generator->withProcessorPipeline(static function (object $pipeline) use ($userProcessors): void {
                $pipeline->remove(Processors\BuildPaths::class);
                $pipeline->insert(new BuildPathsProcessor(), Processors\AugmentParameters::class);
                foreach ($userProcessors as $processor) {
                    $pipeline->add($processor);
                }
            });
        }

        $openapi = $generator->generate($paths, validate: false);

        $jsonArray = Json::decode($openapi->toJson());
        $paths = $jsonArray['paths'] ?? [];
        $jsonArray['paths'] = [];
        $result = [];
        foreach ($paths as $key => $path) {
            [$serverName, $key] = explode('|', $key, 2);
            if (empty($result[$serverName])) {
                $result[$serverName] = $jsonArray;
            }

            if ($svs = $servers[$serverName]['servers'] ?? null) {
                $result[$serverName]['servers'] = $svs;
            }

            if ($info = $servers[$serverName]['info'] ?? null) {
                $result[$serverName]['info'] = $info;
            }

            $result[$serverName]['paths'][$key] = $path;
        }

        $path = $this->config->get('swagger.json_dir', BASE_PATH . '/storage/swagger');
        $yamlPath = $this->config->get('swagger.yaml_dir');

        foreach ($result as $serverName => $json) {
            if ($path !== null && ! is_dir($path)) {
                @mkdir($path, 0755, true);
            }
            if ($path !== null) {
                file_put_contents(rtrim($path, '/') . '/' . $serverName . '.json', Json::encode($json));
            }
            if ($yamlPath !== null) {
                if (! is_dir($yamlPath)) {
                    @mkdir($yamlPath, 0755, true);
                }
                file_put_contents(
                    rtrim($yamlPath, '/') . '/' . $serverName . '.yaml',
                    Yaml::dump($json, 20, 2, Yaml::DUMP_OBJECT_AS_MAP)
                );
            }
        }
    }
}
