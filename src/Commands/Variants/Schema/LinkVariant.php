<?php

declare(strict_types=1);

namespace Jengo\Schema\Commands\Variants\Schema;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Model;
use Jengo\Base\Commands\Contracts\CommandVariantInterface;
use Jengo\Base\Tooling\Modifier\ClassModifier;
use Jengo\Schema\Attributes\Model as SchemaModel;
use Jengo\Schema\Attributes\UseSchema;
use Jengo\Schema\Traits\HasSchema;
use ReflectionClass;
use Throwable;

class LinkVariant implements CommandVariantInterface
{
    public static function name(): string
    {
        return 'link';
    }

    public static function description(): string
    {
        return 'Link CodeIgniter 4 models to Jengo Schemas using #[UseSchema] and HasSchema trait.';
    }

    public function arguments(): array
    {
        return [];
    }

    public function options(): array
    {
        return [
            '--model' => 'Specify a specific model class to link (e.g. UserModel or App\Models\UserModel)',
            '--schema' => 'Specify a specific schema class to link to (e.g. UserSchema or App\Schemas\UserSchema)',
            '--dry-run' => 'Simulate linking without modifying files on disk',
            '--force' => 'Force re-linking even if the model already has #[UseSchema]',
            '--with-vendor' => 'Allow linking models inside vendor directory (defaults to false)',
        ];
    }

    public function run(array $params): void
    {
        CLI::write('Linking Models to Jengo Schemas...', 'cyan');

        $modelOption = $this->getOption($params, 'model');
        $schemaOption = $this->getOption($params, 'schema');
        $dryRun = array_key_exists('dry-run', $params) || in_array('--dry-run', $params, true) || (CLI::getOption('dry-run') !== null);
        $force = array_key_exists('force', $params) || in_array('--force', $params, true) || (CLI::getOption('force') !== null);
        $withVendor = array_key_exists('with-vendor', $params) || in_array('--with-vendor', $params, true) || (CLI::getOption('with-vendor') !== null);

        // Explicit link: both --model and --schema provided
        if (! empty($modelOption) && ! empty($schemaOption)) {
            $this->linkSpecific((string) $modelOption, (string) $schemaOption, $dryRun, $force, $withVendor);
            return;
        }

        // Discovery linking
        $this->linkDiscovered($modelOption ? (string) $modelOption : null, $dryRun, $force, $withVendor);
    }

    private function linkSpecific(string $modelClass, string $schemaClass, bool $dryRun, bool $force, bool $withVendor = false): void
    {
        $modelClass = $this->qualifyModelClass($modelClass);
        $schemaClass = $this->qualifySchemaClass($schemaClass);

        if (! class_exists($modelClass)) {
            CLI::error("Model class [{$modelClass}] does not exist.");
            return;
        }

        if (! class_exists($schemaClass)) {
            CLI::error("Schema class [{$schemaClass}] does not exist.");
            return;
        }

        $success = $this->performLink($modelClass, $schemaClass, $dryRun, $force, $withVendor);
        if ($success) {
            CLI::write("Model [{$modelClass}] successfully linked to [{$schemaClass}].", 'green');
        }
    }

    private function linkDiscovered(?string $targetModel, bool $dryRun, bool $force, bool $withVendor = false): void
    {
        $locator = service('locator');
        $schemaMap = []; // [modelClass => schemaClass]

        // 1. Discover Schemas
        try {
            $schemaFiles = $locator->listFiles('Schemas/');
            foreach ($schemaFiles as $file) {
                $className = $locator->findQualifiedNameFromPath($file);
                if ($className && class_exists($className)) {
                    $ref = new ReflectionClass($className);
                    $modelAttrs = $ref->getAttributes(SchemaModel::class);
                    if (! empty($modelAttrs)) {
                        $linkedModel = $modelAttrs[0]->newInstance()->model;
                        if (! empty($linkedModel)) {
                            $schemaMap[$linkedModel] = $className;
                        }
                    }

                    // Also map by convention: App\Schemas\UserSchema -> App\Models\UserModel
                    $shortName = $ref->getShortName();
                    if (str_ends_with($shortName, 'Schema')) {
                        $baseName = substr($shortName, 0, -6);
                        $conventionalModel = "App\\Models\\{$baseName}Model";
                        if (! isset($schemaMap[$conventionalModel])) {
                            $schemaMap[$conventionalModel] = $className;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Gracefully continue
        }

        // 2. Discover Models
        $modelFiles = [];
        try {
            $modelFiles = $locator->listFiles('Models/');
        } catch (Throwable $e) {
            // Gracefully continue
        }

        $linkedCount = 0;
        $targetModelQualified = $targetModel ? $this->qualifyModelClass($targetModel) : null;

        foreach ($modelFiles as $file) {
            $className = $locator->findQualifiedNameFromPath($file);
            if (! $className || ! class_exists($className)) {
                continue;
            }

            if (! is_subclass_of($className, Model::class)) {
                continue;
            }

            if ($targetModelQualified !== null && $className !== $targetModelQualified) {
                continue;
            }

            // Find matching schema
            $matchedSchema = $schemaMap[$className] ?? null;

            if ($matchedSchema === null) {
                // Try guessing schema from model name: App\Models\UserModel -> App\Schemas\UserSchema
                $shortName = (new ReflectionClass($className))->getShortName();
                if (str_ends_with($shortName, 'Model')) {
                    $baseName = substr($shortName, 0, -5);
                    $guessedSchema = "App\\Schemas\\{$baseName}Schema";
                    if (class_exists($guessedSchema)) {
                        $matchedSchema = $guessedSchema;
                    }
                }
            }

            if ($matchedSchema === null) {
                continue;
            }

            if ($this->performLink($className, $matchedSchema, $dryRun, $force, $withVendor)) {
                $linkedCount++;
            }
        }

        if ($dryRun) {
            CLI::write("Simulated linking of {$linkedCount} model(s).", 'green');
        } else {
            CLI::write("Successfully linked {$linkedCount} model(s).", 'green');
        }
    }

    public function performLink(string $modelClass, string $schemaClass, bool $dryRun, bool $force, bool $withVendor = false): bool
    {
        try {
            $ref = new ReflectionClass($modelClass);
            $filePath = $ref->getFileName();

            if (! $filePath || ! is_file($filePath) || ! is_writable($filePath)) {
                CLI::write("Skipping [{$modelClass}]: file unreadable or not writable.", 'yellow');
                return false;
            }

            $isVendor = str_contains($filePath, '/vendor/') && (! defined('APPPATH') || ! str_starts_with($filePath, APPPATH));
            if ($isVendor && ! $withVendor) {
                CLI::write("Skipping vendor model [{$modelClass}].", 'yellow');
                return false;
            }

            $modifier = ClassModifier::fromFile($filePath);

            $hasAttr = $modifier->hasAttribute(UseSchema::class) || $modifier->hasAttribute('UseSchema');
            $hasTrait = $modifier->hasTrait(HasSchema::class) || $modifier->hasTrait('HasSchema');

            if ($hasAttr && $hasTrait && ! $force) {
                CLI::write("Model [{$modelClass}] is already linked to schema.", 'yellow');
                return false;
            }

            if ($force && $hasAttr) {
                $modifier->removeAttribute(UseSchema::class);
            }

            $modifier->addUseStatement(UseSchema::class);
            $modifier->addUseStatement(HasSchema::class);
            $modifier->addUseStatement($schemaClass);

            $modifier->addAttribute(UseSchema::class, [$schemaClass]);
            $modifier->addTrait(HasSchema::class);

            if ($dryRun) {
                CLI::write("  [dry-run] Would link [{$modelClass}] -> [{$schemaClass}]", 'yellow');
                return true;
            }

            $modifier->saveTo($filePath);
            CLI::write("Linked model: [{$modelClass}] -> [{$schemaClass}]", 'green');

            return true;
        } catch (Throwable $e) {
            CLI::error("Failed to link [{$modelClass}]: " . $e->getMessage());
            return false;
        }
    }

    private function qualifyModelClass(string $model): string
    {
        $model = ltrim($model, '\\');
        if (str_contains($model, '\\')) {
            return $model;
        }

        if (class_exists("App\\Models\\{$model}")) {
            return "App\\Models\\{$model}";
        }

        if (class_exists("App\\Models\\{$model}Model")) {
            return "App\\Models\\{$model}Model";
        }

        return "App\\Models\\{$model}";
    }

    private function qualifySchemaClass(string $schema): string
    {
        $schema = ltrim($schema, '\\');
        if (str_contains($schema, '\\')) {
            return $schema;
        }

        if (class_exists("App\\Schemas\\{$schema}")) {
            return "App\\Schemas\\{$schema}";
        }

        if (class_exists("App\\Schemas\\{$schema}Schema")) {
            return "App\\Schemas\\{$schema}Schema";
        }

        return "App\\Schemas\\{$schema}";
    }

    private function getOption(array $params, string $name): ?string
    {
        if (isset($params[$name])) {
            return (string) $params[$name];
        }

        foreach ($params as $i => $param) {
            if ($param === "--{$name}" || $param === "-{$name}") {
                $next = $params[$i + 1] ?? null;
                if ($next !== null && is_string($next) && ! str_starts_with($next, '-')) {
                    return $next;
                }
                return 'true';
            }
            if (str_starts_with((string) $param, "{$name}=")) {
                return substr((string) $param, strlen("{$name}="));
            }
            if (str_starts_with((string) $param, "--{$name}=")) {
                return substr((string) $param, strlen("--{$name}="));
            }
        }

        $opt = CLI::getOption($name);
        return $opt !== null ? (string) $opt : null;
    }
}
