<?php

declare(strict_types=1);

namespace Jengo\Schema\Traits;

use Jengo\Schema\Attributes\UseSchema;
use Jengo\Schema\Metadata\SchemaMetadata;
use Jengo\Schema\Query\FluentQueryAPI;
use Jengo\Schema\Reflection\SchemaReflector;
use ReflectionClass;
use RuntimeException;

trait HasSchema
{
    /**
     * Initializes the model instance with schema metadata.
     * CodeIgniter 4 calls initialize() in BaseModel::__construct().
     */
    protected function initialize(): void
    {
        $parent = get_parent_class($this);

        if ($parent !== false && method_exists($parent, 'initialize')) {
            parent::initialize();
        }

        $this->bootHasSchema();
    }

    /**
     * Synchronize model metadata from the linked schema.
     */
    public function bootHasSchema(): void
    {
        $metadata = static::schemaMetadata();

        // 1. Sync primary key if not set or default
        if ($metadata->primaryKey !== null && ($this->primaryKey === 'id' || empty($this->primaryKey))) {
            $this->primaryKey = $metadata->primaryKey->name;
        }

        // 2. Sync allowed fields (columns that are not derived)
        if (empty($this->allowedFields)) {
            $allowed = [];
            foreach ($metadata->fields as $field) {
                if (! $field->derived) {
                    $allowed[] = $field->name;
                }
            }

            // If not auto-incrementing, ensure primary key is in allowed fields for inserts
            if (isset($this->useAutoIncrement) && $this->useAutoIncrement === false && $metadata->primaryKey !== null) {
                if (! in_array($metadata->primaryKey->name, $allowed, true)) {
                    $allowed[] = $metadata->primaryKey->name;
                }
            }

            $this->allowedFields = $allowed;
        }

        // 3. Sync returnType if schema has an entity defined
        if ($metadata->entityClass !== null && ($this->returnType === 'array' || $this->returnType === 'object' || empty($this->returnType))) {
            $this->returnType = $metadata->entityClass;
            $this->tempReturnType = $this->returnType;
        }
    }

    /**
     * Alias for bootHasSchema to re-sync metadata if needed.
     */
    public function syncSchemaMetadata(): void
    {
        $this->bootHasSchema();
    }

    /**
     * Get a FluentQueryAPI query builder for this model's schema.
     */
    public static function schema(): FluentQueryAPI
    {
        return new FluentQueryAPI(static::schemaClass());
    }

    /**
     * Instance gateway to the schema query builder.
     */
    public function querySchema(): FluentQueryAPI
    {
        return static::schema();
    }

    /**
     * Resolve the linked Schema class name.
     */
    public static function schemaClass(): string
    {
        // 1. Check UseSchema attribute
        $ref = new ReflectionClass(static::class);
        $attributes = $ref->getAttributes(UseSchema::class);

        if (! empty($attributes)) {
            return $attributes[0]->newInstance()->schema;
        }

        // 2. Check property $schema on the model class if declared
        if (property_exists(static::class, 'schema')) {
            $defaultProps = $ref->getDefaultProperties();
            if (! empty($defaultProps['schema'])) {
                return (string) $defaultProps['schema'];
            }
        }

        // 3. Fallback: Check standard naming convention (e.g. App\Models\UserModel -> App\Schemas\UserSchema)
        $shortName = $ref->getShortName();
        if (str_ends_with($shortName, 'Model')) {
            $baseName = substr($shortName, 0, -5);
            $guessedClass = "App\\Schemas\\{$baseName}Schema";
            if (class_exists($guessedClass)) {
                return $guessedClass;
            }
        }

        throw new RuntimeException(sprintf(
            'Model [%s] uses HasSchema trait but has no #[UseSchema] attribute or $schema property defined.',
            static::class
        ));
    }

    /**
     * Reflect and return the SchemaMetadata for this model.
     */
    public static function schemaMetadata(): SchemaMetadata
    {
        return SchemaReflector::reflect(static::schemaClass());
    }
}
